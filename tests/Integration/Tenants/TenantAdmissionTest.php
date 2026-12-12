<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Presentation\Api\Server\CloudDrive\DriveMetricsController;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
use DDD\Tests\CloudDriveServer\Support\HookedDriveDoctrineTransport;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use Doctrine\DBAL\Connection;

/**
 * The admission of fetches (review findings): atomic for every consumer of a queue, so a tenant's burst holds under
 * concurrency; the live consumers count, not the file's number; a tenant whose jobs keep dying is paused on that
 * queue; a fetch that stalled on a tenant opens its breaker and sends it to the back.
 */
class TenantAdmissionTest extends MultiTenantApiTestCase
{
    protected Connection $controlConnection;

    protected function adjustTenantFile(TenantFileFixture $tenantFileFixture): void
    {
        // no consumer number for drive_ingest in the file (its default is 1); burst 2, nothing reserved
        unset($tenantFileFixture->platform['consumers']['drive_ingest']);
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $tenantFileFixture->entriesById[$tenantId]['shares']['drive_ingest'] = ['reserved' => 0, 'burst' => 2];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.heartbeats WHERE queue = ?', ['drive_ingest']);
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_admissions');
        // tenant-b has no work on drive_ingest: only tenant-a is a candidate
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.tenant_queues (queue, tenant_id, hint_seq, not_before) VALUES (?, ?, 0, \'infinity\')',
            ['drive_ingest', 'tenant-b']
        );
    }

    protected function tearDown(): void
    {
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.heartbeats WHERE queue = ?', ['drive_ingest']);
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_admissions');
        $this->controlConnection->close();
        parent::tearDown();
    }

    public function testTheBurstHoldsForConsumersAdmittedAtTheSameTime(): void
    {
        $this->writeFreshHeartbeats(3);
        $this->assertSame('tenant-a', $this->admit('consumer-1')?->tenantId);
        $this->assertSame('tenant-a', $this->admit('consumer-2')?->tenantId);
        $this->assertNull($this->admit('consumer-3'), 'two fetches in progress are tenant-a\'s burst: a third consumer does not ask it');
    }

    public function testTheLiveConsumersCountNotTheFilesNumber(): void
    {
        $this->assertSame('tenant-a', $this->admit('consumer-1')?->tenantId);
        $this->assertNull($this->admit('consumer-2'), 'without heartbeats the file\'s number (default 1) holds');
        $this->writeFreshHeartbeats(3);
        $this->assertSame('tenant-a', $this->admit('consumer-2')?->tenantId, 'three live consumers: the burst may use a second one');
    }

    public function testThreeDeathsWithinTheQueuesWindowPauseTheTenantThere(): void
    {
        $windowSeconds = $this->getTenantControlStoreService()->getQueueQuarantineWindowSeconds('drive_ingest');
        $this->assertGreaterThan(1800, $windowSeconds, 'precondition: the window is derived from the handle deadline, not a fixed half hour');
        // two deaths of different jobs early in the window, the third now: three slow deaths fit in the window
        $this->insertDeathHistory('tenant-a', [$windowSeconds - 30, $windowSeconds - 60]);
        $this->assertSame('tenant-a', $this->admitAndRelease('consumer-1'), 'two deaths do not pause');
        $this->recordDeath('tenant-a', 'a');
        $this->assertNull($this->admit('consumer-1'), 'the third death within the window pauses tenant-a on the queue');
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_pauses WHERE tenant_id = ?', ['tenant-b']), 'only the tenant whose jobs died');
    }

    public function testAQuarantineIsLoggedAndExported(): void
    {
        $recordingDriveControlStoreService = new class () extends DriveControlStoreService {
            /** @var string[] tenant/queue of every quarantine logged */
            public array $loggedQuarantines = [];

            protected function logQuarantine(string $tenantId, string $queueName, int $pausedUntil): void
            {
                $this->loggedQuarantines[] = $tenantId . '/' . $queueName;
                parent::logQuarantine($tenantId, $queueName, $pausedUntil);
            }
        };
        $windowSeconds = $recordingDriveControlStoreService->getQueueQuarantineWindowSeconds('drive_ingest');
        $this->insertDeathHistory('tenant-a', [60, 120]);
        $leaseId = '00000000-0000-4000-a000-000000000777';
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
             VALUES (CAST(? AS uuid), ?, ?, ?, ?, gen_random_uuid(), gen_random_uuid(), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
            [$leaseId, 'consumer-dead-q', 'tenant-a', 'drive_ingest', 'job-q']
        );
        $this->assertSame([], $recordingDriveControlStoreService->loggedQuarantines);
        $recordingDriveControlStoreService->recordDeathOfLease($leaseId);
        $this->assertSame(['tenant-a/drive_ingest'], $recordingDriveControlStoreService->loggedQuarantines, 'the pause is logged when it starts (window ' . $windowSeconds . ' s)');

        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        $metrics = implode("\n", DriveMetricsController::buildPlatformLines($driveMalwareScannersService));
        $this->assertStringContainsString('drive_queue_paused{tenant="tenant-a",queue_name="drive_ingest"} 1', $metrics);
        $this->assertStringContainsString('drive_queue_paused{tenant="tenant-b",queue_name="drive_ingest"} 0', $metrics);
        $this->assertStringContainsString('drive_tenant_up{tenant="tenant-a"} 1', $metrics, 'paused on a queue, still served');
    }

    public function testConcurrentDeathsAreCountedOneAfterTheOther(): void
    {
        // one earlier death; two more die at once: each transaction would count before the other one committed
        $this->insertDeathHistory('tenant-a', [60]);
        $secondDriveControlStoreService = new DriveControlStoreService();
        $secondDriveControlStoreService->getConnection()->executeStatement("SET lock_timeout = '1s'");
        $secondLeaseId = $this->insertLiveLease('tenant-a', 'job-concurrent-b');
        $firstDriveControlStoreService = new class ($secondDriveControlStoreService, $secondLeaseId) extends DriveControlStoreService {
            public bool $isSecondDeathBlocked = false;

            public function __construct(public DriveControlStoreService $otherDriveControlStoreService, public string $otherLeaseId)
            {
            }

            protected function recordTenantQueueDeath(string $tenantId, string $queueName, string $leaseId): void
            {
                parent::recordTenantQueueDeath($tenantId, $queueName, $leaseId);
                // the other death runs now, while this one has counted but not committed
                try {
                    $this->otherDriveControlStoreService->recordDeathOfLease($this->otherLeaseId);
                } catch (\Throwable) {
                    $this->isSecondDeathBlocked = true;
                }
            }
        };
        $firstDriveControlStoreService->recordDeathOfLease($this->insertLiveLease('tenant-a', 'job-concurrent-a'));
        $this->assertTrue($firstDriveControlStoreService->isSecondDeathBlocked, 'the second death waits for the first one\'s count');
        $secondDriveControlStoreService->recordDeathOfLease($secondLeaseId);
        $this->assertSame(1, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_pauses WHERE tenant_id = ? AND paused_until > pg_catalog.now()', ['tenant-a']), 'three deaths, a pause');
        $secondDriveControlStoreService->getConnection()->close();
        $firstDriveControlStoreService->getConnection()->close();
    }

    protected function insertLiveLease(string $tenantId, string $messageId): string
    {
        $leaseId = sprintf('00000000-0000-4000-a000-%012d', random_int(1, 999999999));
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
             VALUES (CAST(? AS uuid), ?, ?, ?, ?, gen_random_uuid(), gen_random_uuid(), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
            [$leaseId, 'consumer-dead-' . $messageId, $tenantId, 'drive_ingest', $messageId]
        );
        return $leaseId;
    }

    public function testDeathsBeforeTheWindowDoNotCount(): void
    {
        $windowSeconds = $this->getTenantControlStoreService()->getQueueQuarantineWindowSeconds('drive_ingest');
        $this->insertDeathHistory('tenant-a', [$windowSeconds + 60, $windowSeconds + 120]);
        $this->recordDeath('tenant-a', 'b');
        $this->assertSame('tenant-a', $this->admitAndRelease('consumer-1'), 'one death in the window');
    }

    public function testAPauseLastsItsTimeAndItsDeathsNeverCountTwice(): void
    {
        $this->insertDeathHistory('tenant-a', [20, 10]);
        $this->recordDeath('tenant-a', 'c');
        $this->assertNull($this->admit('consumer-1'), 'precondition: paused');
        // the deaths leave the window (or are pruned): the pause is the store's, not derived from them
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_queue_deaths WHERE tenant_id = ?', ['tenant-a']);
        $this->assertNull($this->admit('consumer-1'), 'the pause does not end early');
        $this->controlConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_queue_pauses SET paused_until = pg_catalog.now() - interval \'1 second\' WHERE tenant_id = ?', ['tenant-a']);
        $this->assertSame('tenant-a', $this->admitAndRelease('consumer-1'), 'after its time the queue runs again');

        // the deaths that caused the pause are history: one more death does not pause again
        $this->controlConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_queue_pauses SET paused_at = pg_catalog.now() - interval \'5 seconds\' WHERE tenant_id = ?', ['tenant-a']);
        $this->insertDeathHistory('tenant-a', [30, 20]);
        $this->recordDeath('tenant-a', 'd');
        $this->assertSame('tenant-a', $this->admitAndRelease('consumer-1'), 'deaths before the pause are not counted again');
    }

    public function testKillsInTheAckCountForTheTenantsBreaker(): void
    {
        $this->assertFalse($this->isBreakerOpen('tenant-a'), 'precondition: closed');
        foreach ([1, 2, 3] as $killNumber) {
            $leaseId = '00000000-0000-4000-8000-0000000000b' . $killNumber;
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
                 VALUES (?, ?, ?, ?, ?, gen_random_uuid(), gen_random_uuid(), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
                [$leaseId, 'consumer-1', 'tenant-a', 'drive_ingest', '7' . $killNumber]
            );
            // the delete of the handled row hung in tenant-a's database past the ack deadline; the supervisor killed the child
            $driveQueueControlEvent = DriveQueueControlEvent::createKill('consumer-1', 'drive_ingest', DriveQueueConsumerService::PHASE_ACK, $leaseId);
            $this->getTenantControlStoreService()->applyControlEvent($driveQueueControlEvent);
            $this->getTenantControlStoreService()->applyControlEvent($driveQueueControlEvent);
            $this->assertSame('ACK_KILLED', $this->controlConnection->fetchOne('SELECT outcome FROM ' . static::$controlSchemaName . '.leases WHERE lease_id = ?', [$leaseId]), 'no death of the job');
            $this->assertSame($killNumber, $this->findBreakerFailureCount('tenant-a'), 'a failure of the tenant, counted once per event');
            $this->assertSame($killNumber >= 3, $this->isBreakerOpen('tenant-a'), 'three ack stalls within the window open the breaker');
        }
        $this->assertFalse($this->isBreakerOpen('tenant-b'));
    }

    public function testTheFetchAdmissionLastsUntilTheTenantsLastStatementOfTheFetch(): void
    {
        $this->writeFreshHeartbeats(3);
        $observingDriveControlStoreService = new class () extends DriveControlStoreService {
            /** @var int[] admissions in progress when the next due time of the empty queue had been read */
            public array $admissionCountsAfterTheTenantsStatements = [];

            public function noteTenantQueueEmpty(string $queueName, string $tenantId, int $seenHintSequence, ?int $nextAvailableAt): void
            {
                $this->admissionCountsAfterTheTenantsStatements[] = (int)$this->getConnection()->fetchOne($this->qualify('SELECT pg_catalog.count(*) FROM %s.tenant_admissions'));
                parent::noteTenantQueueEmpty($queueName, $tenantId, $seenHintSequence, $nextAvailableAt);
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $observingDriveControlStoreService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()], 'tenant-a has no job');
        $this->assertSame([1], $observingDriveControlStoreService->admissionCountsAfterTheTenantsStatements, 'a hang in the next-due query is still attributed to tenant-a');
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'), 'closed after the fetch');
    }

    /** @param int[] $secondsAgo one death of a different job per entry */
    protected function insertDeathHistory(string $tenantId, array $secondsAgo): void
    {
        foreach ($secondsAgo as $index => $seconds) {
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.tenant_queue_deaths (lease_id, tenant_id, queue, died_at) VALUES (CAST(? AS uuid), ?, ?, pg_catalog.now() - pg_catalog.make_interval(secs => ?))',
                [sprintf('00000000-0000-4000-9000-%012d', random_int(1, 999999999) * 10 + $index), $tenantId, 'drive_ingest', $seconds]
            );
        }
    }

    /** A job of `$tenantId` dies: its live lease with a message recorded as a death (as a restarted consumer does) */
    protected function recordDeath(string $tenantId, string $jobLetter): void
    {
        $leaseId = sprintf('00000000-0000-4000-a000-%012d', random_int(1, 999999999));
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
             VALUES (CAST(? AS uuid), ?, ?, ?, ?, gen_random_uuid(), gen_random_uuid(), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
            [$leaseId, 'consumer-dead-' . $jobLetter, $tenantId, 'drive_ingest', 'job-' . $jobLetter]
        );
        $this->assertSame(1, $this->getTenantControlStoreService()->recordDeathOfLease($leaseId));
    }

    /** Admits a consumer and closes the admission again (the next check starts from the same running count) */
    protected function admitAndRelease(string $consumerId): ?string
    {
        $driveTenantAdmission = $this->admit($consumerId);
        if ($driveTenantAdmission !== null) {
            $this->getTenantControlStoreService()->closeTenantAdmission($driveTenantAdmission);
        }
        return $driveTenantAdmission?->tenantId;
    }

    public function testStalledFetchesCountForTheTenantsBreaker(): void
    {
        // a consumer of this process polls (built like the container's transport, no tenant active)
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
        foreach ([1, 2, 3] as $stallNumber) {
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.tenant_admissions (admission_id, queue, tenant_id, consumer_id, admitted_at, deadline)
                 VALUES (?, ?, ?, ?, pg_catalog.now() - interval \'1 minute\', pg_catalog.now() - interval \'30 seconds\')',
                ['00000000-0000-4000-8000-0000000000a' . $stallNumber, 'drive_ingest', 'tenant-a', 'consumer-gone']
            );
            $this->assertSame([], [...$driveDoctrineTransport->get()]);
            $this->assertSame($stallNumber >= 3, $this->isBreakerOpen('tenant-a'), 'one stall is a failure; three within the window open the breaker (§3.3.1b)');
        }
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'));
    }

    public function testSupervisorKillsInFetchAreTheTenantsAndCountForItsBreaker(): void
    {
        $this->writeFreshHeartbeats(3);
        $driveTenantAdmission = $this->admit('consumer-1');
        $this->assertSame('tenant-a', $driveTenantAdmission?->tenantId);
        // the child waited on tenant-a past its fetch deadline; the supervisor's kill names the admission it reported
        $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::createKill('consumer-1', 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, $driveTenantAdmission->admissionId));
        $this->assertSame('tenant-a', $this->controlConnection->fetchOne('SELECT tenant_id FROM ' . static::$controlSchemaName . '.kills WHERE lease_id = ?', [$driveTenantAdmission->admissionId]), 'the kill is the tenant\'s, not default');
        $this->assertSame(1, $this->findBreakerFailureCount('tenant-a'), 'a failure of the tenant');
        $this->assertFalse($this->isBreakerOpen('tenant-a'), 'one kill does not open it (a slow moment)');
        foreach (['consumer-2', 'consumer-3'] as $consumerId) {
            $nextAdmission = $this->admit($consumerId);
            $this->assertSame('tenant-a', $nextAdmission?->tenantId);
            $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::createKill($consumerId, 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, $nextAdmission->admissionId));
        }
        $this->assertTrue($this->isBreakerOpen('tenant-a'), 'three within the window do');
        $this->assertNull($this->admit('consumer-4'), 'no consumer waits on it again');
    }

    public function testAPredecessorsLeasesAreSettledBeforeATenantIsChosen(): void
    {
        $this->writeFreshHeartbeats(3);
        $consumerId = 'consumer-restarted';
        // the dead predecessor (same consumer id under the same supervisor) held tenant-a's whole burst of two
        foreach ([1, 2] as $leaseNumber) {
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
                 VALUES (?, ?, ?, ?, ?, ?, ?, pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
                ['00000000-0000-4000-8000-00000000010' . $leaseNumber, $consumerId, 'tenant-a', 'drive_ingest', (string)$leaseNumber, '00000000-0000-4000-8000-00000000020' . $leaseNumber, '00000000-0000-4000-8000-00000000030' . $leaseNumber]
            );
        }
        $this->assertNull($this->admit('consumer-other'), 'precondition: the predecessor\'s leases fill tenant-a\'s burst');
        $driveQueueConsumerService = DDDService::instance()->getService(DriveQueueConsumerService::class);
        $arePredecessorDeathsRecorded = new \ReflectionProperty($driveQueueConsumerService, 'arePredecessorDeathsRecorded');
        $wereRecorded = $arePredecessorDeathsRecorded->getValue($driveQueueConsumerService);
        $arePredecessorDeathsRecorded->setValue($driveQueueConsumerService, false);
        putenv(DriveQueueConsumerService::CONSUMER_ID_ENV . '=' . $consumerId);
        try {
            $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
            [...$driveDoctrineTransport->get()];
        } finally {
            putenv(DriveQueueConsumerService::CONSUMER_ID_ENV);
            $arePredecessorDeathsRecorded->setValue($driveQueueConsumerService, $wereRecorded);
        }
        $this->assertSame(0, (int)$this->controlConnection->fetchOne(
            'SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.leases WHERE consumer_id = ? AND closed_at IS NULL',
            [$consumerId]
        ), 'the restarted consumer settles its predecessor\'s leases although they keep the tenant from being admitted');
        $this->assertSame(2, (int)$this->controlConnection->fetchOne(
            'SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.deaths WHERE tenant_id = ? AND queue = ?',
            ['tenant-a', 'drive_ingest']
        ), 'each is a death of its job');
        $this->assertSame(0, $this->getTenantControlStoreService()->findTenantQueueStates('drive_ingest')->findStateOfTenant('tenant-a')->runningCount, 'the burst is free again');
    }

    public function testAnAdmissionTurnsIntoTheLeaseOnlyWhileItIsValid(): void
    {
        $this->writeFreshHeartbeats(3);
        $driveControlStoreService = $this->getTenantControlStoreService();
        $attach = fn (DriveTenantAdmission $driveTenantAdmission, string $messageNumber): string => $this->runInTenant('tenant-a', static function () use ($driveControlStoreService, $driveTenantAdmission, $messageNumber): string {
            $driveQueueLease = $driveControlStoreService->claimLease('consumer-1', 'drive_ingest', 30);
            return $driveControlStoreService->attachMessageToLease($driveQueueLease, $messageNumber, '00000000-0000-4000-8000-00000000040' . $messageNumber, '00000000-0000-4000-8000-00000000050' . $messageNumber, 60, true, $driveTenantAdmission->admissionId);
        });
        $countLeases = fn (): int => (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.leases WHERE tenant_id = ? AND queue = ? AND closed_at IS NULL', ['tenant-a', 'drive_ingest']);
        $countAdmissions = fn (): int => (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions');

        $validAdmission = $this->admit('consumer-1');
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ATTACHED, $attach($validAdmission, '1'));
        $this->assertSame([1, 0], [$countLeases(), $countAdmissions()], 'the admission became the lease in one step');

        $lateAdmission = $this->admit('consumer-2');
        $this->assertNotNull($lateAdmission);
        // the fetch took longer than its deadline: another consumer may already hold the slot
        $this->controlConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_admissions SET deadline = pg_catalog.now() - interval \'1 second\' WHERE admission_id = ?', [$lateAdmission->admissionId]);
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED, $attach($lateAdmission, '2'));
        $this->assertSame(1, $countLeases(), 'no lease for a row fetched under an expired admission');
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_admissions');
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED, $attach($lateAdmission, '3'), 'nor under one that was removed (expired and reaped as a stall)');
        $this->assertSame(1, $countLeases());
    }

    public function testTheControlStoresTimeInAFetchIsThePlatformsNotTheTenants(): void
    {
        $this->writeFreshHeartbeats(3);
        $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
            /** @var array<int, string|null> the lease (admission) id of every FETCH report, in order */
            public array $reportedFetchAttributions = [];

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds): void
            {
                if ($phase === self::PHASE_FETCH) {
                    $this->reportedFetchAttributions[] = $leaseId;
                }
            }
        };
        $observingDriveControlStoreService = new class ($recordingDriveQueueConsumerService) extends DriveControlStoreService {
            /** @var array<string, string|null> the attribution in force when a statement of the control store started */
            public array $attributionsAtControlStatements = [];

            public function __construct(public DriveQueueConsumerService $recordingConsumerService)
            {
            }

            public function claimLease(string $consumerId, string $queueName, int $deadlineSeconds): ?\DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease
            {
                $this->attributionsAtControlStatements['claimLease'] = $this->findCurrentAttribution();
                return parent::claimLease($consumerId, $queueName, $deadlineSeconds);
            }

            public function noteTenantQueueEmpty(string $queueName, string $tenantId, int $seenHintSequence, ?int $nextAvailableAt): void
            {
                $this->attributionsAtControlStatements['noteTenantQueueEmpty'] = $this->findCurrentAttribution();
                parent::noteTenantQueueEmpty($queueName, $tenantId, $seenHintSequence, $nextAvailableAt);
            }

            protected function findCurrentAttribution(): ?string
            {
                $reported = $this->recordingConsumerService->reportedFetchAttributions;
                return $reported === [] ? 'none' : end($reported);
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $observingDriveControlStoreService;
        $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()], 'tenant-a has no job');
        $admissionIds = array_values(array_filter($recordingDriveQueueConsumerService->reportedFetchAttributions));
        $this->assertNotSame([], $admissionIds, 'the statements on tenant-a\'s database run under its admission');
        $this->assertCount(1, array_unique($admissionIds));
        $this->assertSame(['claimLease' => null, 'noteTenantQueueEmpty' => null], $observingDriveControlStoreService->attributionsAtControlStatements, 'the control store\'s statements are the platform\'s');
    }

    public function testAnEmptyFetchLowersTheTenantsHintAfterLeavingIt(): void
    {
        // review finding: the hint was written after the leave, for no tenant, and the failure was swallowed
        $this->writeFreshHeartbeats(3);
        $this->controlConnection->executeStatement(
            'UPDATE ' . static::$controlSchemaName . '.tenant_queues SET not_before = \'infinity\' WHERE queue = ? AND tenant_id = ?',
            ['drive_ingest', 'tenant-b']
        );
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
        $this->assertSame([], [...$driveDoctrineTransport->get()], 'tenant-a has no job');
        $this->assertSame('infinity', $this->controlConnection->fetchOne('SELECT not_before::text FROM ' . static::$controlSchemaName . '.tenant_queues WHERE queue = ? AND tenant_id = ?', ['drive_ingest', 'tenant-a']), 'no due row: no hint');
        $this->assertFalse($this->controlConnection->fetchOne('SELECT failure_count FROM ' . static::$controlSchemaName . '.tenant_bookkeeping_failures WHERE tenant_id = ?', ['tenant-a']));
    }

    public function testAHintThatCannotBeWrittenIsCounted(): void
    {
        $this->writeFreshHeartbeats(3);
        $failingHintDriveControlStoreService = new class () extends DriveControlStoreService {
            public function noteTenantQueueEmpty(string $queueName, string $tenantId, int $seenHintSequence, ?int $nextAvailableAt): void
            {
                throw new \RuntimeException('the hint is not written');
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $failingHintDriveControlStoreService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()]);
        $this->assertSame(1, (int)$this->controlConnection->fetchOne(
            'SELECT failure_count FROM ' . static::$controlSchemaName . '.tenant_bookkeeping_failures WHERE tenant_id = ? AND operation = ?',
            ['tenant-a', DriveControlStoreService::BOOKKEEPING_HINT_EMPTY]
        ));
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        $this->assertContains('drive_tenant_bookkeeping_failures_total{tenant="tenant-a",operation="hint_empty"} 1', DriveMetricsController::buildPlatformLines($driveMalwareScannersService));
        $failingHintDriveControlStoreService->getConnection()->close();
    }

    protected function isBreakerOpen(string $tenantId): bool
    {
        return (bool)$this->controlConnection->fetchOne('SELECT is_open FROM ' . static::$controlSchemaName . '.tenant_breakers WHERE tenant_id = ?', [$tenantId]);
    }

    protected function findBreakerFailureCount(string $tenantId): int
    {
        return (int)$this->controlConnection->fetchOne('SELECT failure_count FROM ' . static::$controlSchemaName . '.tenant_breakers WHERE tenant_id = ?', [$tenantId]);
    }

    protected function admit(string $consumerId): ?DriveTenantAdmission
    {
        $driveTenantAdmission = $this->getTenantControlStoreService()->admitTenantFetch(DriveTenantContextService::instance()->getRegistry(), 'drive_ingest', $consumerId, 30, 30);
        return $driveTenantAdmission?->tenantId === '' ? null : $driveTenantAdmission;
    }

    protected function writeFreshHeartbeats(int $consumerCount): void
    {
        for ($consumer = 1; $consumer <= $consumerCount; $consumer++) {
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.heartbeats (consumer_id, queue, child_pid, phase, beat_at) VALUES (?, ?, NULL, ?, pg_catalog.now())
                 ON CONFLICT (consumer_id) DO UPDATE SET beat_at = pg_catalog.now(), queue = EXCLUDED.queue',
                ['test-consumer-' . $consumer, 'drive_ingest', 'IDLE']
            );
        }
    }
}

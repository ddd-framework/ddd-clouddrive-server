<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransport;
use DDD\Presentation\Api\Server\CloudDrive\DriveMetricsController;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Tests\CloudDriveServer\Support\HookedDriveDoctrineTransport;
use DDD\Tests\CloudDriveServer\Support\SilentDatabaseDriveTenantContextService;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Tests\CloudDriveServer\Support\RecordingDriveTenantCommandSubscriber;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use Symfony\Component\Console\Output\BufferedOutput;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Envelope;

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
        // a test skipped in setUp (no S3 store in this run) never opened the control connection
        if (isset($this->controlConnection)) {
            $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.heartbeats WHERE queue = ?', ['drive_ingest']);
            $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_admissions');
            $this->controlConnection->close();
        }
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

    public function testRepeatedDeathsOfOneJobAreOnePoisonItemAndNeverPauseTheTenant(): void
    {
        $originUuid = '00000000-0000-4000-8000-00000000a001';
        foreach ([1, 2, 3] as $expectedDeathCount) {
            $leaseId = sprintf('00000000-0000-4000-a000-%012d', random_int(1, 999999999));
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
                 VALUES (CAST(? AS uuid), ?, ?, ?, ?, gen_random_uuid(), CAST(? AS uuid), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
                [$leaseId, 'consumer-poison', 'tenant-a', 'drive_ingest', 'job-poison', $originUuid]
            );
            $this->assertSame($expectedDeathCount, $this->getTenantControlStoreService()->recordDeathOfLease($leaseId), 'the job\'s own count goes on (queue.maxDeathsPerJob)');
        }
        $this->assertSame(1, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_deaths WHERE tenant_id = ?', ['tenant-a']), 'only its first death is the tenant\'s');
        $this->assertSame('tenant-a', $this->admitAndRelease('consumer-1'), 'one poison job never pauses the lane');
        $this->recordDeath('tenant-a', 'other-1');
        $this->recordDeath('tenant-a', 'other-2');
        $this->assertNull($this->admit('consumer-1'), 'three different jobs dying still pause it');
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

    public function testADeathWhileTheQueueIsPausedDoesNotCountTowardsTheNextPause(): void
    {
        // review finding: a death recorded after the pause began (one that waited for the count's lock, a job still
        // running when the pause came) counted towards the next pause
        $this->recordDeath('tenant-a', 'p1');
        $this->recordDeath('tenant-a', 'p2');
        $this->recordDeath('tenant-a', 'p3');
        $this->assertTrue($this->isQueuePaused('tenant-a'), 'three deaths, a pause');
        $this->recordDeath('tenant-a', 'p4');
        $this->getTenantControlStoreService()->liftTenantQueuePause('drive_ingest', 'tenant-a');
        $this->recordDeath('tenant-a', 'p5');
        $this->recordDeath('tenant-a', 'p6');
        $this->assertFalse($this->isQueuePaused('tenant-a'), 'two deaths after the pause: the one during it belongs to the first');
        $this->recordDeath('tenant-a', 'p7');
        $this->assertTrue($this->isQueuePaused('tenant-a'), 'the third after it pauses again');
    }

    protected function isQueuePaused(string $tenantId): bool
    {
        return (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_pauses WHERE tenant_id = ? AND queue = ? AND paused_until > pg_catalog.now()', [$tenantId, 'drive_ingest']) > 0;
    }

    public function testAnAdmissionExpiredMostlyInTheTenantsTimeIsOneStallAtItsClose(): void
    {
        // review findings: tenant time just under the deadline plus the store's time expired the admission at every
        // poll and nothing was counted; then three in a row counted whatever caused the expiry (and on one consumer
        // the third charge fell outside the breaker's window): each such admission is judged once, by whose time it was
        $this->writeFreshHeartbeats(3);
        $alwaysExpiredDriveControlStoreService = new class () extends DriveControlStoreService {
            public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, ?string $originUuid, int $handleDeadlineSeconds, bool $isFetchAttach = false, ?string $admissionId = null): string
            {
                return self::ATTACH_RESULT_ADMISSION_EXPIRED;
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $alwaysExpiredDriveControlStoreService;
        $this->runInTenant('tenant-a', fn () => $hookedDriveDoctrineTransport->send(new Envelope(new DriveIngestBlobMessage(987655, 'file.txt'))));
        // the tenant's own time was the larger share: one stall per admission
        $hookedDriveDoctrineTransport->measuredTenantShareOverride = 0.6;
        for ($poll = 1; $poll <= 2; $poll++) {
            $this->runInTenant('tenant-a', fn () => $this->getTenantControlStoreService()->noteTenantQueueWork('drive_ingest', time(), 'tenant-a'));
            $this->assertSame([], [...$hookedDriveDoctrineTransport->get()], 'released unrun');
            $this->assertSame($poll, $this->findBreakerFailureCount('tenant-a'), 'each such admission counted once, at its close');
        }
    }

    public function testTheAdmissionsOwnTransactionCountsIntoItsPlatformTime(): void
    {
        // review finding: the share was measured from the first attribution after the admission returned, so 27 s of
        // the store's time before it and 4 s of the tenant's made a 98 % tenant share and a stall
        foreach ([27.0 => 0, 0.0 => 1] as $admissionSeconds => $expectedFailureCount) {
            $this->writeFreshHeartbeats(3);
            $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
            $slowAdmissionDriveControlStoreService = new class ($hookedDriveDoctrineTransport, (float)$admissionSeconds) extends DriveControlStoreService {
                public function __construct(public HookedDriveDoctrineTransport $clockedTransport, public float $admissionSeconds)
                {
                }

                public function admitTenantFetch(DriveTenantRegistry $driveTenantRegistry, string $queueName, string $consumerId, int $fetchDeadlineSeconds, int $heartbeatFreshSeconds, array $excludedTenantIds = []): ?DriveTenantAdmission
                {
                    $driveTenantAdmission = parent::admitTenantFetch($driveTenantRegistry, $queueName, $consumerId, $fetchDeadlineSeconds, $heartbeatFreshSeconds, $excludedTenantIds);
                    $this->clockedTransport->advanceClockSeconds($this->admissionSeconds);
                    return $driveTenantAdmission;
                }

                public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, ?string $originUuid, int $handleDeadlineSeconds, bool $isFetchAttach = false, ?string $admissionId = null): string
                {
                    return self::ATTACH_RESULT_ADMISSION_EXPIRED;
                }
            };
            $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $slowAdmissionDriveControlStoreService;
            // the tenant's first span (its enter up to the claim) takes 4 s
            $isFirstPlatformAttribution = true;
            $hookedDriveDoctrineTransport->beforeAttribution = function (bool $isPlatformTime) use ($hookedDriveDoctrineTransport, &$isFirstPlatformAttribution): void {
                if ($isPlatformTime && $isFirstPlatformAttribution) {
                    $isFirstPlatformAttribution = false;
                    $hookedDriveDoctrineTransport->advanceClockSeconds(4.0);
                }
            };
            $this->runInTenant('tenant-a', fn () => $hookedDriveDoctrineTransport->send(new Envelope(new DriveIngestBlobMessage(987657, 'file.txt'))));
            $this->runInTenant('tenant-a', fn () => $this->getTenantControlStoreService()->noteTenantQueueWork('drive_ingest', time(), 'tenant-a'));
            $this->assertSame([], [...$hookedDriveDoctrineTransport->get()], 'released unrun');
            $this->assertSame($expectedFailureCount, $this->findBreakerFailureCount('tenant-a'), $admissionSeconds . ' s in the admission, 4 s on the tenant');
            $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_breakers');
        }
    }

    public function testTheMaintenanceOrderRotatesByTheRoundsTheControlStoreCounts(): void
    {
        // review finding: the rotation came from the clock divided by the round's length, so rounds of another length
        // than planned could start with the same tenant again: the store counts the rounds
        $driveControlStoreService = $this->getTenantControlStoreService();
        $firstRoundNumber = $driveControlStoreService->advanceMaintenanceRoundNumber('app:drive:maintain');
        $this->assertSame($firstRoundNumber + 1, $driveControlStoreService->advanceMaintenanceRoundNumber('app:drive:maintain'), 'one more per round');
        $firstTenantIds = [];
        for ($round = 1; $round <= 2; $round++) {
            $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
            $recordingDriveTenantCommandSubscriber->maintenanceRoundNumberOverride = null;
            $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 1, DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME);
            $this->assertCount(2, $recordingDriveTenantCommandSubscriber->startedTenantIds, 'every tenant runs');
            $firstTenantIds[] = $recordingDriveTenantCommandSubscriber->startedTenantIds[0];
        }
        $this->assertNotSame($firstTenantIds[0], $firstTenantIds[1], 'two tenants: consecutive rounds start with the other one');
    }

    public function testAnAdmissionExpiredMostlyInThePlatformsTimeIsNoStall(): void
    {
        // review finding: every third expired attach was a stall, also when the store's delays used up the admission
        $this->writeFreshHeartbeats(3);
        $alwaysExpiredDriveControlStoreService = new class () extends DriveControlStoreService {
            public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, ?string $originUuid, int $handleDeadlineSeconds, bool $isFetchAttach = false, ?string $admissionId = null): string
            {
                return self::ATTACH_RESULT_ADMISSION_EXPIRED;
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $alwaysExpiredDriveControlStoreService;
        $this->runInTenant('tenant-a', fn () => $hookedDriveDoctrineTransport->send(new Envelope(new DriveIngestBlobMessage(987656, 'file.txt'))));
        $hookedDriveDoctrineTransport->measuredTenantShareOverride = DriveDoctrineTransport::EXPIRED_ADMISSION_TENANT_SHARE;
        for ($poll = 1; $poll <= 4; $poll++) {
            $this->runInTenant('tenant-a', fn () => $this->getTenantControlStoreService()->noteTenantQueueWork('drive_ingest', time(), 'tenant-a'));
            $this->assertSame([], [...$hookedDriveDoctrineTransport->get()], 'released unrun');
        }
        $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'), 'half the time or less: the platform caused it, repetition alone is no stall');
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

    public function testAnAckKilledOnTheControlStoreIsNoFailureOfTheTenant(): void
    {
        foreach ([1, 2, 3] as $killNumber) {
            $leaseId = '00000000-0000-4000-8000-0000000000c' . $killNumber;
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
                 VALUES (?, ?, ?, ?, ?, gen_random_uuid(), gen_random_uuid(), pg_catalog.now(), pg_catalog.now() + interval \'1 hour\')',
                [$leaseId, 'consumer-1', 'tenant-a', 'drive_ingest', '8' . $killNumber]
            );
            // the outcome on the shared control store hung past the ack deadline (the child reported platform time)
            $platformKill = DriveQueueControlEvent::createKill('consumer-1', 'drive_ingest', DriveQueueConsumerService::PHASE_ACK, $leaseId, true);
            $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::fromLine($platformKill->toLine()));
            $this->assertSame('ACK_KILLED', $this->controlConnection->fetchOne('SELECT outcome FROM ' . static::$controlSchemaName . '.leases WHERE lease_id = ?', [$leaseId]), 'still no death of the job');
        }
        $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'));
        $this->assertFalse($this->isBreakerOpen('tenant-a'));
    }

    public function testAnAckReportsTheControlStoresPartAsThePlatformsAndTheDeleteAsTheTenants(): void
    {
        $this->writeFreshHeartbeats(3);
        $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
            /** @var string[] `ACK` reports in order: `platform` or `tenant` */
            public array $reportedAckAttributions = [];

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
            {
                if ($phase === self::PHASE_ACK && $leaseId !== null) {
                    $this->reportedAckAttributions[] = $isPlatformTime ? 'platform' : 'tenant';
                }
            }
        };
        $observingDriveControlStoreService = new class ($recordingDriveQueueConsumerService) extends DriveControlStoreService {
            public ?string $attributionAtCloseLease = null;

            public function __construct(public DriveQueueConsumerService $recordingConsumerService)
            {
            }

            public function closeLease(string $leaseId, string $outcome, ?string $messageUuid = null): void
            {
                $reported = $this->recordingConsumerService->reportedAckAttributions;
                $this->attributionAtCloseLease = $reported === [] ? 'none' : end($reported);
                parent::closeLease($leaseId, $outcome, $messageUuid);
            }
        };
        $this->runInTenant('tenant-a', fn () => $this->getTenantControlStoreService()->noteTenantQueueWork('drive_ingest', time()));
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $observingDriveControlStoreService;
        $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
        $this->runInTenant('tenant-a', fn () => $hookedDriveDoctrineTransport->send(new Envelope(new DriveIngestBlobMessage(987654, 'file.txt'))));
        $envelopes = [...$hookedDriveDoctrineTransport->get()];
        $this->assertCount(1, $envelopes, 'tenant-a\'s job');
        $hookedDriveDoctrineTransport->ack($envelopes[0]);
        $this->assertSame('platform', $observingDriveControlStoreService->attributionAtCloseLease, 'the outcome on the control store is the platform\'s time');
        $this->assertSame(['platform', 'tenant'], $recordingDriveQueueConsumerService->reportedAckAttributions, 'then the delete in the tenant\'s database is the tenant\'s');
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

    public function testEveryExpiredAdmissionIsChargedOnceByItsOwnKill(): void
    {
        // three fetches of tenant-a hung on its database; their admissions expire before the supervisor's kill events
        // arrive (the store was busy): each kill still counts for its own admission, exactly once
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
        $admissionIds = [];
        foreach ([1, 2, 3] as $stallNumber) {
            $admissionIds[] = $admissionId = '00000000-0000-4000-8000-0000000000a' . $stallNumber;
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.tenant_admissions (admission_id, queue, tenant_id, consumer_id, admitted_at, deadline)
                 VALUES (?, ?, ?, ?, pg_catalog.now() - interval \'1 minute\', pg_catalog.now() - interval \'30 seconds\')',
                [$admissionId, 'drive_ingest', 'tenant-a', 'consumer-gone-' . $stallNumber]
            );
        }
        $this->assertSame([], [...$driveDoctrineTransport->get()]);
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'), 'expired');
        $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'), 'an expiry alone charges nobody: whose time ran out only the kill knows');
        foreach ($admissionIds as $index => $admissionId) {
            $driveQueueControlEvent = DriveQueueControlEvent::createKill('consumer-gone-' . ($index + 1), 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, $admissionId);
            $this->getTenantControlStoreService()->applyControlEvent($driveQueueControlEvent);
            $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::fromLine($driveQueueControlEvent->toLine()));
            $this->assertSame($index + 1, $this->findBreakerFailureCount('tenant-a'), 'one failure per expired admission, never deduplicated by tenant');
        }
        $this->assertTrue($this->isBreakerOpen('tenant-a'), 'three stalls within the window open the breaker');
    }

    public function testAPlatformKillOfAFetchChargesNoTenantAlsoAfterItsAdmissionExpired(): void
    {
        $this->writeFreshHeartbeats(3);
        foreach ([1, 2, 3] as $stallNumber) {
            $driveTenantAdmission = $this->admit('consumer-' . $stallNumber);
            $this->assertSame('tenant-a', $driveTenantAdmission?->tenantId);
            if ($stallNumber === 2) {
                // the control store stalled long enough for the admission to expire before the kill was applied
                $this->controlConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_admissions SET deadline = pg_catalog.now() - interval \'1 second\' WHERE admission_id = ?', [$driveTenantAdmission->admissionId]);
                $this->admitAndRelease('consumer-expiring');
            }
            // the child was killed while it worked on the control store for this admission (reported as platform time)
            $platformKill = DriveQueueControlEvent::createKill('consumer-' . $stallNumber, 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, $driveTenantAdmission->admissionId, true);
            $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::fromLine($platformKill->toLine()));
            $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'), 'the platform\'s time is no failure of tenant-a');
        }
        $this->assertFalse($this->isBreakerOpen('tenant-a'));
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'), 'every killed admission ended');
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
            /** @var array<int, string|null> the lease (admission) id of every FETCH report, in order, `platform:` prefixed for the platform's time */
            public array $reportedFetchAttributions = [];

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
            {
                if ($phase === self::PHASE_FETCH) {
                    $this->reportedFetchAttributions[] = ($isPlatformTime ? 'platform:' : '') . $leaseId;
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
        $reportedAttributions = $recordingDriveQueueConsumerService->reportedFetchAttributions;
        $tenantAdmissionIds = array_values(array_filter($reportedAttributions, static fn (string $attribution): bool => !str_starts_with($attribution, 'platform:')));
        $this->assertNotSame([], $tenantAdmissionIds, 'the statements on tenant-a\'s database run under its admission');
        $this->assertCount(1, array_unique($tenantAdmissionIds));
        $platformAttribution = 'platform:' . $tenantAdmissionIds[0];
        $this->assertSame(['claimLease' => $platformAttribution, 'noteTenantQueueEmpty' => $platformAttribution], $observingDriveControlStoreService->attributionsAtControlStatements, 'the control store\'s statements are the platform\'s, the admission named (a kill there charges nobody, also after it expired)');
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

    public function testAControlStoreThatCannotConfirmATenantCostsItNothing(): void
    {
        // decision: a control-store stall or outage never costs a tenant (the identity claim on entering it included)
        $this->writeFreshHeartbeats(3);
        $this->runInTenant('tenant-a', fn () => $this->getTenantControlStoreService()->noteTenantQueueWork('drive_ingest', time()));
        $driveTenantContextService = DriveTenantContextService::instance();
        $verifiedKeys = new \ReflectionProperty($driveTenantContextService, 'verifiedDatabaseIdentityTenantKeys');
        $verifiedKeysBefore = $verifiedKeys->getValue($driveTenantContextService);
        $readFailureUntil = new \ReflectionProperty(DriveControlStoreService::class, 'readFailureRememberedUntil');
        $driveControlStoreService = $this->getTenantControlStoreService();
        try {
            $verifiedKeys->setValue($driveTenantContextService, []);
            // the store failed a read a moment ago: entering tenant-a cannot confirm its identity (not tried again)
            $readFailureUntil->setValue($driveControlStoreService, time() + 60);
            $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
            $this->assertSame([], [...$driveDoctrineTransport->get()], 'tenant-a is not asked');
            try {
                $this->runInTenant('tenant-a', static fn () => null);
                $this->fail('the identity could not be confirmed: not served');
            } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
                $this->assertTrue($driveTenantUnavailableException->isPlatformCause);
            }
            $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'), 'nothing counted for tenant-a');
        } finally {
            $readFailureUntil->setValue($driveControlStoreService, 0);
            $verifiedKeys->setValue($driveTenantContextService, $verifiedKeysBefore);
        }
    }

    public function testAFetchWhoseTenantTimeAddsUpPastTheDeadlineIsAStallAtItsClose(): void
    {
        // review finding: every phase under the supervisor's deadline, all together past it: the consumer closed its
        // own expired admission and no failure was ever counted
        $this->writeFreshHeartbeats(3);
        $slowTenantDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $slowTenantDriveDoctrineTransport->secondsPerClockReading = 20.0;
        $this->assertSame([], [...$slowTenantDriveDoctrineTransport->get()], 'tenant-a has no job');
        $this->assertSame(1, $this->findBreakerFailureCount('tenant-a'), 'one stall of tenant-a, counted at the close');
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'), 'closed');
        $quickDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $this->assertSame([], [...$quickDriveDoctrineTransport->get()]);
        $this->assertSame(1, $this->findBreakerFailureCount('tenant-a'), 'a quick fetch is no stall');
    }

    public function testOnlyTheIdentityClaimOfTheEnterIsThePlatformsTime(): void
    {
        // review finding: the whole enter was reported as the platform's time, its statements on the tenant's database too
        $this->writeFreshHeartbeats(3);
        $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
            /** @var string[] `FETCH` reports of an admission in order: `platform` or `tenant` */
            public array $reportedFetchAttributions = [];

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
            {
                if ($phase === self::PHASE_FETCH && $leaseId !== null) {
                    $this->reportedFetchAttributions[] = $isPlatformTime ? 'platform' : 'tenant';
                }
            }
        };
        $observingDriveControlStoreService = new class ($recordingDriveQueueConsumerService) extends DriveControlStoreService {
            public ?string $attributionAtClaim = null;

            public function __construct(public DriveQueueConsumerService $recordingConsumerService)
            {
            }

            public function claimTenantDatabaseIdentity(string $systemIdentifier, int $databaseOid, string $tenantId): string
            {
                $reported = $this->recordingConsumerService->reportedFetchAttributions;
                $this->attributionAtClaim = $reported === [] ? 'none' : end($reported);
                return parent::claimTenantDatabaseIdentity($systemIdentifier, $databaseOid, $tenantId);
            }
        };
        $freshDriveTenantContextService = new class ($observingDriveControlStoreService) extends DriveTenantContextService {
            public function __construct(protected DriveControlStoreService $observingDriveControlStoreService)
            {
                parent::__construct();
            }

            protected function getDriveControlStoreService(): DriveControlStoreService
            {
                return $this->observingDriveControlStoreService;
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
        $hookedDriveDoctrineTransport->driveTenantContextServiceOverride = $freshDriveTenantContextService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()]);
        $this->assertSame('platform', $observingDriveControlStoreService->attributionAtClaim, 'the claim on the control store is the platform\'s time');
        $this->assertSame(['tenant', 'platform', 'tenant'], array_slice($recordingDriveQueueConsumerService->reportedFetchAttributions, 0, 3), 'the identity question before it and the tenant\'s statements after it are the tenant\'s');
    }

    public function testTheTrustCheckChargesEachQueryToTheSideItAsks(): void
    {
        // review finding: after the identity claim the whole trust check was the tenant's time, its questions to the
        // control store too: a store stalling on the role check was killed as the tenant's and counted for its breaker
        $this->writeFreshHeartbeats(3);
        $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
            public string $currentAttribution = 'none';

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
            {
                if ($phase === self::PHASE_FETCH && $leaseId !== null) {
                    $this->currentAttribution = $isPlatformTime ? 'platform' : 'tenant';
                }
            }
        };
        $observingDriveControlStoreService = new class ($recordingDriveQueueConsumerService) extends DriveControlStoreService {
            /** @var string[] `<side asked>:<attribution reported>` per question of the trust check */
            public array $observedQuestions = [];

            public function __construct(public DriveQueueConsumerService $recordingConsumerService)
            {
            }

            public function findServerIdentity(Connection $connection): ?string
            {
                $this->observedQuestions[] = ($connection === $this->getConnection() ? 'store' : 'tenant') . ':' . $this->recordingConsumerService->currentAttribution;
                return parent::findServerIdentity($connection);
            }

            protected function isRoleOfServer(string $roleName): bool
            {
                $this->observedQuestions[] = 'store:' . $this->recordingConsumerService->currentAttribution;
                return parent::isRoleOfServer($roleName);
            }
        };
        $freshDriveTenantContextService = new class ($observingDriveControlStoreService) extends DriveTenantContextService {
            public function __construct(protected DriveControlStoreService $observingDriveControlStoreService)
            {
                parent::__construct();
            }

            protected function getDriveControlStoreService(): DriveControlStoreService
            {
                return $this->observingDriveControlStoreService;
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
        $hookedDriveDoctrineTransport->driveTenantContextServiceOverride = $freshDriveTenantContextService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()]);
        $observedQuestions = array_values(array_unique($observingDriveControlStoreService->observedQuestions));
        $this->assertContains('store:platform', $observedQuestions, 'the trust check asked the store');
        $this->assertContains('tenant:tenant', $observedQuestions, 'and the tenant\'s connection');
        $this->assertSame([], array_values(array_diff($observedQuestions, ['store:platform', 'tenant:tenant'])), 'each question is charged to the side it asks');
    }

    public function testTheTenantsRollbackAfterTheTrustCheckIsTheTenantsTime(): void
    {
        // review finding: the rollback on the tenant's connection ran after the trust check's store part, still as the
        // platform's time: a tenant database hanging there was killed as the platform's and never counted
        $this->writeFreshHeartbeats(3);
        $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
            public string $currentAttribution = 'none';

            public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
            {
                if ($phase === self::PHASE_FETCH && $leaseId !== null) {
                    $this->currentAttribution = $isPlatformTime ? 'platform' : 'tenant';
                }
            }
        };
        $rollbackObservingDriveTenantContextService = new class ($recordingDriveQueueConsumerService) extends DriveTenantContextService {
            /** @var string[] the attribution at each rollback of a bounded transaction */
            public array $attributionsAtRollback = [];

            public function __construct(public DriveQueueConsumerService $recordingConsumerService)
            {
                parent::__construct();
            }

            protected function rollBackTenantConnectionQuietly(Connection $tenantConnection): void
            {
                $this->attributionsAtRollback[] = $this->recordingConsumerService->currentAttribution;
                parent::rollBackTenantConnectionQuietly($tenantConnection);
            }
        };
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
        $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
        $hookedDriveDoctrineTransport->driveTenantContextServiceOverride = $rollbackObservingDriveTenantContextService;
        $this->assertSame([], [...$hookedDriveDoctrineTransport->get()]);
        $this->assertGreaterThanOrEqual(2, count($rollbackObservingDriveTenantContextService->attributionsAtRollback), 'the identity question and the trust check each rolled back');
        $this->assertSame(['tenant'], array_values(array_unique($rollbackObservingDriveTenantContextService->attributionsAtRollback)), 'every rollback waits on the tenant: its time');
    }

    public function testAFailedStoreStepOfTheEnterStaysThePlatformsTimeUntilTheClose(): void
    {
        // review finding: after a failed claim the phase went back to the tenant, and the breaker write and the close
        // of the admission on the store ran as the tenant's time
        foreach (['claim', 'trust'] as $failingStep) {
            $this->writeFreshHeartbeats(3);
            $recordingDriveQueueConsumerService = new class () extends DriveQueueConsumerService {
                /** @var string[] `FETCH` reports of an admission in order: `platform` or `tenant` */
                public array $reportedFetchAttributions = [];

                public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
                {
                    if ($phase === self::PHASE_FETCH && $leaseId !== null) {
                        $this->reportedFetchAttributions[] = $isPlatformTime ? 'platform' : 'tenant';
                    }
                }
            };
            $failingDriveControlStoreService = new class ($failingStep) extends DriveControlStoreService {
                public ?string $attributionsAtFailure = null;

                public function __construct(public string $failingStep)
                {
                }

                public function claimTenantDatabaseIdentity(string $systemIdentifier, int $databaseOid, string $tenantId): string
                {
                    if ($this->failingStep === 'claim') {
                        throw new \RuntimeException('the store stalls at the claim');
                    }
                    return parent::claimTenantDatabaseIdentity($systemIdentifier, $databaseOid, $tenantId);
                }

                protected function isRoleOfServer(string $roleName): bool
                {
                    throw new \RuntimeException('the store stalls at the role check');
                }
            };
            $freshDriveTenantContextService = new class ($failingDriveControlStoreService) extends DriveTenantContextService {
                public function __construct(protected DriveControlStoreService $failingDriveControlStoreService)
                {
                    parent::__construct();
                }

                protected function getDriveControlStoreService(): DriveControlStoreService
                {
                    return $this->failingDriveControlStoreService;
                }
            };
            $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
            $hookedDriveDoctrineTransport->driveQueueConsumerServiceOverride = $recordingDriveQueueConsumerService;
            $hookedDriveDoctrineTransport->driveTenantContextServiceOverride = $freshDriveTenantContextService;
            try {
                $this->assertSame([], [...$hookedDriveDoctrineTransport->get()]);
            } finally {
                // the failure is remembered (in the cache too): forgotten for the next case and test
                $failingDriveControlStoreService->noteStoreReadSucceeded();
            }
            $reported = $recordingDriveQueueConsumerService->reportedFetchAttributions;
            $this->assertContains('platform', $reported, $failingStep);
            // the failed store step, the breaker's bookkeeping and the close: no tenant span between them
            $this->assertSame(['platform', 'platform', 'platform'], array_slice($reported, -3), $failingStep . ': the store\'s steps after the failure are the platform\'s');
            if ($failingStep === 'claim') {
                $afterClaim = array_slice($reported, (int)array_search('platform', $reported, true));
                $this->assertNotContains('tenant', $afterClaim, 'never back to the tenant after a failed claim');
            }
            $this->assertSame(0, $this->findBreakerFailureCount('tenant-a'), $failingStep . ': nothing counted for tenant-a');
        }
    }

    public function testADatabaseSilentAfterTheHandshakeOpensItsBreakerOnFreshConsumers(): void
    {
        // review finding: the whole enter was the platform's time, so a tenant database that hung on the identity
        // question of a freshly started consumer was killed as the platform's and never counted
        $this->writeFreshHeartbeats(3);
        for ($freshConsumer = 1; $freshConsumer <= DriveTenantBreakerService::FAILURE_THRESHOLD; $freshConsumer++) {
            $freshDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue('drive_ingest');
            $freshDriveDoctrineTransport->driveTenantContextServiceOverride = new SilentDatabaseDriveTenantContextService();
            $startedAt = microtime(true);
            $this->assertSame([], [...$freshDriveDoctrineTransport->get()]);
            $this->assertLessThan(8, microtime(true) - $startedAt, 'the silent identity question ends at its statement timeout, under the fetch deadline');
        }
        $this->assertTrue($this->isBreakerOpen('tenant-a'), 'three fresh consumers, three counted failures of the tenant');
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

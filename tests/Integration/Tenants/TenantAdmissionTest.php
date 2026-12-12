<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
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

    public function testATenantWhoseJobsKeepDyingIsPausedOnThatQueue(): void
    {
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.deaths (tenant_id, queue, origin_uuid, death_count, last_death_at) VALUES (?, ?, ?, 1, pg_catalog.now()), (?, ?, ?, 2, pg_catalog.now())',
            ['tenant-a', 'drive_ingest', '00000000-0000-4000-8000-000000000001', 'tenant-a', 'drive_ingest', '00000000-0000-4000-8000-000000000002']
        );
        $this->assertNull($this->admit('consumer-1'), 'three deaths of different jobs within the window pause the tenant on the queue');
        $this->controlConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.deaths SET last_death_at = pg_catalog.now() - interval \'31 minutes\' WHERE tenant_id = ?', ['tenant-a']);
        $this->assertSame('tenant-a', $this->admit('consumer-1')?->tenantId, 'after the window the queue runs again');
    }

    public function testAStalledFetchOpensTheTenantsBreaker(): void
    {
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.tenant_admissions (admission_id, queue, tenant_id, consumer_id, admitted_at, deadline)
             VALUES (?, ?, ?, ?, pg_catalog.now() - interval \'1 minute\', pg_catalog.now() - interval \'30 seconds\')',
            ['00000000-0000-4000-8000-0000000000aa', 'drive_ingest', 'tenant-a', 'consumer-gone']
        );
        // a consumer of this process polls (built like the container's transport, no tenant active)
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
        $this->assertSame([], [...$driveDoctrineTransport->get()]);
        $this->assertTrue((new DriveTenantBreakerService())->findState('tenant-a')->isOpen, 'the stalled tenant\'s breaker is open');
        $this->assertSame(0, (int)$this->controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_admissions'));
    }

    public function testASupervisorKillInFetchIsTheTenantsAndOpensItsBreaker(): void
    {
        $this->writeFreshHeartbeats(3);
        $driveTenantAdmission = $this->admit('consumer-1');
        $this->assertSame('tenant-a', $driveTenantAdmission?->tenantId);
        // the child waited on tenant-a past its fetch deadline; the supervisor's kill names the admission it reported
        $this->getTenantControlStoreService()->applyControlEvent(DriveQueueControlEvent::createKill('consumer-1', 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, $driveTenantAdmission->admissionId));
        $this->assertSame('tenant-a', $this->controlConnection->fetchOne('SELECT tenant_id FROM ' . static::$controlSchemaName . '.kills WHERE lease_id = ?', [$driveTenantAdmission->admissionId]), 'the kill is the tenant\'s, not default');
        $this->assertTrue((new DriveTenantBreakerService())->findState('tenant-a')->isOpen);
        $this->assertNull($this->admit('consumer-2'), 'no consumer waits on it again');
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

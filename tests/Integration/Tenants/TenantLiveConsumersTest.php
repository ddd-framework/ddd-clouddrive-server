<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use Doctrine\DBAL\Connection;

/**
 * The live consumers are measured, never taken from the file (review finding): heartbeats that stop while the file
 * still names three consumers leave only the asking consumer, so burst work stops before reserved work; the platform
 * view exports the measured count and the consumers missing for the reservations.
 */
class TenantLiveConsumersTest extends MultiTenantApiTestCase
{
    protected Connection $controlConnection;

    protected function adjustTenantFile(TenantFileFixture $tenantFileFixture): void
    {
        $tenantFileFixture->platform['consumers']['drive_ingest'] = 3;
        $tenantFileFixture->entriesById['tenant-a']['shares']['drive_ingest'] = ['reserved' => 1, 'burst' => 2];
        $tenantFileFixture->entriesById['tenant-b']['shares']['drive_ingest'] = ['reserved' => 0, 'burst' => 2];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.heartbeats WHERE queue = ?', ['drive_ingest']);
        $this->controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_admissions');
        // tenant-a has no work: tenant-b's burst is the only candidate
        $this->controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.tenant_queues (queue, tenant_id, hint_seq, not_before) VALUES (?, ?, 0, \'infinity\')',
            ['drive_ingest', 'tenant-a']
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

    public function testWithoutHeartbeatsOnlyTheAskingConsumerCountsNotTheFilesNumber(): void
    {
        // no fresh heartbeat (the supervisors stopped beating; the file still says 3): only the asking consumer counts
        $this->assertSame('tenant-b', $this->admit('consumer-1', false), 'the asking consumer serves the burst');
        $this->assertNull($this->admit('consumer-2'), 'a second fetch of the burst would need a consumer nobody measured');
        $this->writeFreshHeartbeats(['consumer-2', 'consumer-3']);
        $this->assertSame('tenant-b', $this->admit('consumer-2'), 'with three measured consumers it may');
    }

    public function testThePlatformViewExportsTheLiveConsumersAndTheirDeficit(): void
    {
        $platformCredential = 'cred-platform-' . bin2hex(random_bytes(12));
        $this->tenantFileFixture->platform['credentials'] = [['sha256' => hash('sha256', $platformCredential)]];
        $this->tenantFileFixture->install();
        $this->writeFreshHeartbeats(['consumer-1']);
        $metrics = (string)$this->callApi('GET', '/metrics', null, null, null, [], $platformCredential)->getContent();
        $this->assertStringContainsString('drive_consumers_live{queue_name="drive_ingest"} 1', $metrics);
        $this->assertStringContainsString('drive_consumers_reservation_deficit{queue_name="drive_ingest"} 1', $metrics, 'reserved 1 + 1 needs two');
    }

    protected function admit(string $consumerId, bool $isClosedAgain = true): ?string
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        $driveTenantAdmission = $driveControlStoreService->admitTenantFetch(DriveTenantContextService::instance()->getRegistry(), 'drive_ingest', $consumerId, 30, 30);
        if ($driveTenantAdmission !== null && $driveTenantAdmission->tenantId !== '') {
            if ($isClosedAgain) {
                $driveControlStoreService->closeTenantAdmission($driveTenantAdmission);
            }
            return $driveTenantAdmission->tenantId;
        }
        return null;
    }

    /** @param string[] $consumerIds */
    protected function writeFreshHeartbeats(array $consumerIds): void
    {
        foreach ($consumerIds as $consumerId) {
            $this->controlConnection->executeStatement(
                'INSERT INTO ' . static::$controlSchemaName . '.heartbeats (consumer_id, queue, child_pid, phase, beat_at) VALUES (?, ?, NULL, ?, pg_catalog.now())
                 ON CONFLICT (consumer_id) DO UPDATE SET beat_at = pg_catalog.now(), queue = EXCLUDED.queue',
                [$consumerId, 'drive_ingest', 'IDLE']
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;

/**
 * D10 of the multi-tenant plan: a rescan is a job of the tenant's own queue (R-D4/R-D8), `/metrics` has a tenant view
 * and a platform view (H-D2).
 */
class TenantScansAndMetricsTest extends MultiTenantApiTestCase
{
    public function testARescanIsQueuedInTheTenantsOwnQueue(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-rescan');
        $upload = $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'a.txt', 'content of tenant a');
        $versionId = (int)($upload['driveNode']['latestVersionId'] ?? $upload['driveNode']['currentVersionId']);
        $consumer = $this->runConsumer('drive_ingest', 1);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());

        $response = $this->callAs('tenant-a', 'POST', '/api/drive/versions/' . $versionId . '/rescan', [], static::systemClaims(), 'rescan-1');
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertSame(['state' => DriveBlob::STATE_RELEASED, 'isQueued' => true], array_intersect_key(static::json($response), ['state' => 1, 'isQueued' => 1]), 'the state it has until the queued scan ran');

        $countIngestMessages = static fn (): int => (int)\DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . " WHERE queue_name = 'drive_ingest'"
        );
        $this->assertSame(1, $this->runInTenant('tenant-a', $countIngestMessages), 'the scan waits in tenant a\'s queue');
        $this->assertSame(0, $this->runInTenant('tenant-b', $countIngestMessages), 'nothing in tenant b\'s queue');
    }

    public function testMetricsOfATenantShowItsOwnQueuesOnly(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-metrics');
        $upload = $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'm.txt', 'metrics');
        $this->assertSame(200, $this->callAs('tenant-a', 'POST', '/api/drive/versions/' . (int)($upload['driveNode']['latestVersionId'] ?? $upload['driveNode']['currentVersionId']) . '/rescan', [], static::systemClaims(), 'rescan-m')->getStatusCode());

        $tenantAMetrics = (string)$this->callApi('GET', '/metrics', null, null, null, [], $this->tenantFileFixture->credentialsById['tenant-a'])->getContent();
        $tenantBResponse = $this->callApi('GET', '/metrics', null, null, null, [], $this->tenantFileFixture->credentialsById['tenant-b']);
        $this->assertSame(200, $tenantBResponse->getStatusCode(), (string)$tenantBResponse->getContent());
        $tenantBMetrics = (string)$tenantBResponse->getContent();
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_ingest"} 2', $tenantAMetrics, 'the upload\'s ingest and the rescan');
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_ingest"} 0', $tenantBMetrics, 'tenant b sees its own queue only');
        foreach ([$tenantAMetrics, $tenantBMetrics] as $tenantMetrics) {
            $this->assertStringNotContainsString('tenant=', $tenantMetrics, 'a tenant view names no tenant');
            $this->assertStringNotContainsString('drive_tenant_', $tenantMetrics);
        }
    }

    public function testThePlatformViewReadsNoTenantDatabase(): void
    {
        $platformCredential = 'cred-platform-' . bin2hex(random_bytes(12));
        $this->tenantFileFixture->platform['credentials'] = [['sha256' => hash('sha256', $platformCredential)]];
        $this->tenantFileFixture->install();

        $response = $this->callApi('GET', '/metrics', null, null, null, [], $platformCredential);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $metrics = (string)$response->getContent();
        $this->assertStringContainsString('drive_tenants_served 2', $metrics);
        $this->assertStringContainsString('drive_tenant_breaker_open{tenant="tenant-a"} 0', $metrics);
        $this->assertStringContainsString('drive_tenant_breaker_open{tenant="tenant-b"} 0', $metrics);
        $this->assertStringNotContainsString('drive_messenger_messages', $metrics, 'no number of a tenant database');
        $this->assertNull(DriveTenantContextService::instance()->getActiveTenant());

        // the platform credential reaches nothing else
        $this->assertSame(401, $this->callApi('GET', '/api/drive/spaces', null, static::systemClaims(), null, [], $platformCredential)->getStatusCode());
    }
}

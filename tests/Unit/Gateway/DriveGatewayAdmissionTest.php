<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmission;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * The `admit` pool's decision in multi-tenant mode (review findings): the platform credential reaches `/metrics` through
 * the shipped gateway and nothing else; a tenant waiting for its secrets is refused as TENANT_UNAVAILABLE (503 with
 * Retry-After at nginx, docs/api.md › 1.8), not as a broken gateway.
 */
class DriveGatewayAdmissionTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected string $slotDirectory;

    protected string $platformCredential;

    protected function setUp(): void
    {
        parent::setUp();
        $this->slotDirectory = sys_get_temp_dir() . '/drive-admission-test-' . bin2hex(random_bytes(4));
        mkdir($this->slotDirectory, 0700, true);
        (new DriveAdmissionSlotFile($this->slotDirectory . '/slots', 4, null))->initialize();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a', ['database' => 'db_a']);
        $this->tenantFileFixture->addTenant('tenant-b', ['database' => 'db_a']);
        // tenant-b's entry names another database than its secrets: it waits for its secrets
        $this->tenantFileFixture->entriesById['tenant-b']['resourceFingerprints']['database']
            = DriveTenantFingerprints::buildDatabaseFingerprint($this->tenantFileFixture->fingerprintKey, '127.0.0.1', '5436', 'db_b');
        $this->platformCredential = 'cred-platform-' . bin2hex(random_bytes(12));
        $this->tenantFileFixture->platform['credentials'] = [['sha256' => hash('sha256', $this->platformCredential)]];
        $this->tenantFileFixture->install();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        exec('rm -rf ' . escapeshellarg($this->slotDirectory));
        parent::tearDown();
    }

    public function testThePlatformCredentialPassesForMetricsOnly(): void
    {
        $metricsResult = DriveGatewayAdmission::admitRequest($this->buildServerParameters($this->platformCredential, '/metrics?x=1'));
        $this->assertSame(200, $metricsResult->statusCode);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string)$metricsResult->admissionId);
        foreach (['/api/drive/spaces', '/metrics/../api/drive/spaces', '/metricsx'] as $otherPath) {
            $this->assertSame(401, DriveGatewayAdmission::admitRequest($this->buildServerParameters($this->platformCredential, $otherPath))->statusCode, $otherPath);
        }
        $this->assertSame(200, DriveGatewayAdmission::admitRequest($this->buildServerParameters($this->tenantFileFixture->credentialsById['tenant-a'], '/metrics'))->statusCode, 'a tenant\'s own view');
        $this->assertSame(401, DriveGatewayAdmission::admitRequest($this->buildServerParameters('cred-unknown-' . bin2hex(random_bytes(8)), '/metrics'))->statusCode);
    }

    public function testATenantWaitingForItsSecretsIsUnavailableNotUnknown(): void
    {
        $driveGatewayAdmissionResult = DriveGatewayAdmission::admitRequest($this->buildServerParameters($this->tenantFileFixture->credentialsById['tenant-b'], '/api/drive/spaces'));
        $this->assertSame(403, $driveGatewayAdmissionResult->statusCode);
        $this->assertSame(DriveGatewayAdmission::REFUSAL_TENANT_UNAVAILABLE, $driveGatewayAdmissionResult->refusal);
        $nginxConfiguration = (string)file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
        $this->assertMatchesRegularExpression(
            '/if \(\$drive_refusal = ' . DriveGatewayAdmission::REFUSAL_TENANT_UNAVAILABLE . '\) \{ add_header Retry-After \d+ always; return 503 \'[^\']*"reasonCode":"TENANT_UNAVAILABLE"\}\'; \}/',
            $nginxConfiguration,
            'nginx answers it as docs/api.md says'
        );
    }

    /** @return array<string, string> the FastCGI parameters of the admission subrequest */
    protected function buildServerParameters(string $credential, string $requestUri): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $credential,
            'REQUEST_URI' => $requestUri,
            DriveAdmissionSlotFile::SLOT_FILE_PARAMETER => $this->slotDirectory . '/slots',
            DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => '4',
        ];
    }
}

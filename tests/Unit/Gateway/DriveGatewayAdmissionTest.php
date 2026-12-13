<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmission;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveTenantRequestRate;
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

    protected string $rateLimitedTenantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->slotDirectory = sys_get_temp_dir() . '/drive-admission-test-' . bin2hex(random_bytes(4));
        mkdir($this->slotDirectory, 0700, true);
        (new DriveAdmissionSlotFile($this->slotDirectory . '/slots', 4, null))->initialize();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a', ['database' => 'db_a']);
        $this->tenantFileFixture->addTenant('tenant-b', ['database' => 'db_a']);
        $this->tenantFileFixture->addTenant('tenant-r' . bin2hex(random_bytes(3)));
        $this->rateLimitedTenantId = (string)array_key_last($this->tenantFileFixture->entriesById);
        $this->tenantFileFixture->entriesById[$this->rateLimitedTenantId]['limits'] = ['requestsPerMinute' => 2];
        // no reserved slots: the other tenants' and the platform's admissions stay as they were
        $this->tenantFileFixture->entriesById[$this->rateLimitedTenantId]['shares']['web'] = ['reserved' => 0, 'burst' => 2];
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

    /**
     * A tenant past its requests of the minute is refused as a rate refusal (`rate`, Retry-After until the next minute),
     * which nginx answers 429 REQUEST_RATE_EXCEEDED with `X-Drive-Refusal: rate`; no free slot stays `slots`
     */
    public function testARequestRateRefusalIsToldApartFromNoFreeSlot(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('the request rate is counted in APCu (apc.enable_cli=1)');
        }
        $credential = $this->tenantFileFixture->credentialsById[$this->rateLimitedTenantId];
        $results = [];
        for ($request = 0; $request < 3; $request++) {
            $results[] = DriveGatewayAdmission::admitRequest($this->buildServerParameters($credential, '/api/drive/spaces'));
        }
        if ($results[2]->statusCode === 200) {
            $this->markTestSkipped('the minute turned between the requests');
        }
        $this->assertSame(403, $results[2]->statusCode);
        $this->assertSame(DriveGatewayAdmission::REFUSAL_REQUEST_RATE, $results[2]->refusal);
        $this->assertGreaterThanOrEqual(1, (int)$results[2]->retryAfterSeconds);
        $this->assertLessThanOrEqual(60, (int)$results[2]->retryAfterSeconds);
        $nginxConfiguration = (string)file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
        $this->assertMatchesRegularExpression(
            '/if \(\$drive_refusal = ' . DriveGatewayAdmission::REFUSAL_REQUEST_RATE . '\) \{ add_header Retry-After \$drive_retry_after always; add_header X-Drive-Refusal rate always; return 429 \'[^\']*"reasonCode":"REQUEST_RATE_EXCEEDED"\}\'; \}/',
            $nginxConfiguration
        );
        $this->assertMatchesRegularExpression(
            '/if \(\$drive_refusal = ' . DriveGatewayAdmission::REFUSAL_NO_SLOT . '\) \{ add_header Retry-After 1 always; add_header X-Drive-Refusal slots always; return 429 /',
            $nginxConfiguration
        );
        $this->assertSame(4, substr_count($nginxConfiguration, 'auth_request_set $drive_retry_after $upstream_http_x_drive_retry_after;'), 'every admitted location passes it on (the byte routes, the delivery reads, the delivery issue, the rest)');
    }

    public function testTheSecondsUntilTheNextMinute(): void
    {
        $this->assertSame(60, DriveTenantRequestRate::findSecondsUntilNextMinute(120));
        $this->assertSame(1, DriveTenantRequestRate::findSecondsUntilNextMinute(179));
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

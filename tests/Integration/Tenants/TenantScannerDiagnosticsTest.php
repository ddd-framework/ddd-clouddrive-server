<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Services\Server\ClamdDriveMalwareScannerService;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\LimitReportingTestDriveMalwareScanner;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use Symfony\Component\Process\Process;

/**
 * Review finding: the SYSTEM status of a tenant returned clamd's VERSION reply (up to 200 characters) in its problem
 * text. Multi-tenant, no reply text of the shared clamd reaches a tenant, and the web asks clamd nothing.
 */
class TenantScannerDiagnosticsTest extends MultiTenantApiTestCase
{
    protected ?Process $fakeClamdProcess = null;

    protected string $socketPath = '';

    protected function tearDown(): void
    {
        $this->fakeClamdProcess?->stop(1);
        @unlink($this->socketPath);
        unset($_ENV[ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME], $_SERVER[ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME]);
        $this->getDriveMalwareScannersService()->setDriveMalwareScanners([new LimitReportingTestDriveMalwareScanner()]);
        parent::tearDown();
    }

    protected function getDriveMalwareScannersService(): DriveMalwareScannersService
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        return $driveMalwareScannersService;
    }

    public function testNoScannerReplyReachesATenant(): void
    {
        $sentinel = 'LEAKED-' . bin2hex(random_bytes(12));
        $this->socketPath = sys_get_temp_dir() . '/fake-clamd-' . bin2hex(random_bytes(4)) . '.sock';
        $this->fakeClamdProcess = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Support/fake-clamd.php', $this->socketPath, 'ClamAV 1.0.0/27000/' . $sentinel]);
        $this->fakeClamdProcess->start();
        for ($attempt = 0; $attempt < 50 && !file_exists($this->socketPath); $attempt++) {
            usleep(100000);
        }
        $_ENV[ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME] = $_SERVER[ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME] = 'unix://' . $this->socketPath;
        Config::overrideSettingForTest('CloudDrive.Server.settings', ['malwareScanner' => 'clamd'] + (array)Config::get('CloudDrive.Server.settings'));

        /** @var ClamdDriveMalwareScannerService $clamdDriveMalwareScannerService */
        $clamdDriveMalwareScannerService = DDDService::instance()->getService(ClamdDriveMalwareScannerService::class);
        $this->getDriveMalwareScannersService()->setDriveMalwareScanners([$clamdDriveMalwareScannerService, new LimitReportingTestDriveMalwareScanner()]);
        $response = $this->callAs('tenant-a', 'GET', '/api/drive/system/status', null, static::systemClaims());
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertStringNotContainsString($sentinel, (string)$response->getContent());
        $this->assertNull(static::json($response)['scannerProblem'] ?? null);
        $this->assertStringNotContainsString($sentinel, (string)$this->callApi('GET', '/metrics', null, null, null, [], $this->tenantFileFixture->credentialsById['tenant-a'])->getContent());
    }
}

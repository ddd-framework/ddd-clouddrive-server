<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Sandbox;

use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * Multi-tenant mode in a container that cannot run the sandbox (Docker's default seccomp, AppArmor and masked /proc):
 * the probe finds it, renditions are off with the reason in the status, merges answer NOT_MERGEABLE, nothing converts
 * outside a sandbox. Run by tests/Sandbox/run-in-image.sh in a default container
 * (DDD_CLOUDDRIVE_SERVER_TEST_SANDBOX=unavailable; skipped otherwise).
 */
class DriveConverterSandboxUnavailableTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        if (getenv(DriveConverterSandboxTest::SANDBOX_TEST_VARIABLE) !== 'unavailable') {
            $this->markTestSkipped('run by tests/Sandbox/run-in-image.sh in a container without the sandbox');
        }
        DriveConverterIsolationService::resetProbedConverterIdentities();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
    }

    protected function tearDown(): void
    {
        if (!isset($this->tenantFileFixture)) {
            return;
        }
        $this->tenantFileFixture->uninstall();
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        DriveConverterIsolationService::resetProbedConverterIdentities();
    }

    public function testRenditionsAndMergesAreOffWithTheReason(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        $driveOfficeRenditionSettings = $driveOfficeRenditionsService->getSettings();

        $this->assertFalse($driveOfficeRenditionSettings->enabled);
        $this->assertStringContainsString('the converter sandbox cannot run in this container', (string)$driveOfficeRenditionSettings->converterSandboxProblem);
        /** @var DriveTextMergeService $driveTextMergeService */
        $driveTextMergeService = DDDService::instance()->getService(DriveTextMergeService::class);
        $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, $driveTextMergeService->mergeTexts("one\n", "mine\n", "theirs\n")->outcome);
    }
}

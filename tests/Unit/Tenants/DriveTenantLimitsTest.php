<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Tests\CloudDriveServer\Support\WebProcessDriveTenantContextService;
use PHPUnit\Framework\TestCase;

/**
 * The tenant limits are enforced (review findings): the largest file, the web scratch budget of all of a tenant's
 * processes together, temp directories per process emptied on leave and deleted for dead processes, converters and
 * merges off while the per-job sandbox cannot run.
 */
class DriveTenantLimitsTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['limits'] = ['maxFileBytes' => 1000, 'webScratchBytes' => 4096];
        $this->tenantFileFixture->installMultiTenantProcess();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
    }

    public function testMaxFileBytesCapsEverySpace(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $driveSpace = new DriveSpace();
        $driveSpace->maxFileSizeBytes = 1024 * 1024 * 1024;
        $this->assertSame(1000, $driveSpace->getEffectiveMaxFileSizeBytes());
    }

    public function testTemporaryDirectoryIsPerProcessAndEmptiedOnLeave(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $tenantDirectory = $driveTenantContextService->getTenantTemporaryDirectory('tenant-a');
        // a dead process left its directory
        @mkdir($tenantDirectory . '/999999', 0700, true);
        file_put_contents($tenantDirectory . '/999999/left-behind', str_repeat('x', 100));
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $temporaryFilePath = (string)$driveTenantContextService->createTemporaryFile('test-');

        $this->assertSame(realpath($tenantDirectory . '/' . getmypid()), realpath(dirname($temporaryFilePath)));
        $this->assertDirectoryDoesNotExist($tenantDirectory . '/999999', 'deleted before the new directory counts');
        $driveTenantContextService->leaveTenant();
        $this->assertFileDoesNotExist($temporaryFilePath, 'emptied when the process leaves the tenant');
    }

    public function testWebScratchBudgetCountsEveryProcessOfTheTenant(): void
    {
        $webProcessDriveTenantContextService = new WebProcessDriveTenantContextService();
        $driveTenant = $webProcessDriveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $webProcessDriveTenantContextService->assumeDatabaseIdentitiesVerified([$driveTenant->id . '@' . $driveTenant->generation]);
        $webProcessDriveTenantContextService->enterTenant($driveTenant);
        $this->assertSame(4096, $webProcessDriveTenantContextService->findTenantScratchRoomBytes());
        file_put_contents((string)$webProcessDriveTenantContextService->createTemporaryFile('test-'), str_repeat('x', 1000));
        // another live FPM child of the same tenant (this test's parent process stands in for it)
        $otherChildDirectory = $webProcessDriveTenantContextService->getTenantTemporaryDirectory('tenant-a') . '/' . posix_getppid();
        @mkdir($otherChildDirectory, 0700, true);
        file_put_contents($otherChildDirectory . '/other', str_repeat('x', 3000));
        $this->assertSame(96, $webProcessDriveTenantContextService->findTenantScratchRoomBytes());
        DriveTenantContextService::deleteDirectory($otherChildDirectory);
        $webProcessDriveTenantContextService->abandonTenant();
    }

    public function testConvertersAndMergesAreOffInMultiTenantModeWithoutTheSandbox(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        DriveConverterIsolationService::rememberSandboxRuntimeProblem('the converter sandbox cannot run in this container (test)');
        try {
            $driveTenantContextService = DriveTenantContextService::instance();
            $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
            $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_SANDBOX, DriveOfficeRenditionSettings::fromConfig()->isolation, 'multi-tenant: only the sandbox, whatever the settings say');
            /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
            $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
            $driveOfficeRenditionSettings = $driveOfficeRenditionsService->getSettings();
            $this->assertFalse($driveOfficeRenditionSettings->enabled);
            $this->assertStringContainsString('cannot run in this container', (string)$driveOfficeRenditionSettings->converterSandboxProblem);
            /** @var DriveTextMergeService $driveTextMergeService */
            $driveTextMergeService = DDDService::instance()->getService(DriveTextMergeService::class);
            $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, $driveTextMergeService->mergeTexts("a\n", "b\n", "c\n")->outcome);
        } finally {
            DriveConverterIsolationService::resetProbedConverterIdentities();
        }
    }

    public function testScratchIsReservedForTheWholePodBeforeItIsWritten(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $reservationsDirectory = sys_get_temp_dir() . '/' . DriveTenantContextService::TEMPORARY_DIRECTORY_NAME . '/.reservations';
        @mkdir($reservationsDirectory, 0700, true);
        // another live consumer of the pod (this test's parent process) holds 900 bytes; a dead one held 5000
        file_put_contents($reservationsDirectory . '/' . posix_getppid(), '900 tenant-b');
        file_put_contents($reservationsDirectory . '/999998', '5000');
        try {
            $this->assertFalse($driveTenantContextService->reserveScratchBytes(200, 1000), 'the reservations of the pod count together');
            $this->assertTrue($driveTenantContextService->reserveScratchBytes(100, 1000), 'a dead process holds nothing');
            $this->assertFileDoesNotExist($reservationsDirectory . '/999998');
            $driveTenantContextService->releaseScratchBytes();
            $this->assertFileDoesNotExist($reservationsDirectory . '/' . getmypid());
        } finally {
            @unlink($reservationsDirectory . '/' . posix_getppid());
            $driveTenantContextService->releaseScratchBytes();
        }
    }
}

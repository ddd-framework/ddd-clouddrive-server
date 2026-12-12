<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterRun;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterSandboxRequest;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The converter sandbox's settings and its fail-closed rule (docs/operations.md › Converter isolation), on any host: the
 * probe's answer is given, not measured. What the sandbox enforces is tested inside the image (tests/Sandbox).
 */
class DriveConverterSandboxSettingsTest extends TestCase
{
    protected const string SANDBOX_PROBLEM = 'the converter sandbox cannot run in this container (test)';

    protected ?TenantFileFixture $tenantFileFixture = null;

    protected function tearDown(): void
    {
        $this->tenantFileFixture?->uninstall();
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        DriveConverterIsolationService::resetProbedConverterIdentities();
    }

    public function testTheSettingsReadTheSandbox(): void
    {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray([
            'isolation' => 'sandbox',
            'sandboxScratchBytes' => 1048576,
            'sandboxSeccompProgramPath' => '/etc/clouddrive/converter.bpf',
            'maxFileBytes' => 2048,
        ]);
        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_SANDBOX, $driveOfficeRenditionSettings->isolation);
        $this->assertSame(1048576, $driveOfficeRenditionSettings->sandboxScratchBytes);
        $this->assertSame('/etc/clouddrive/converter.bpf', $driveOfficeRenditionSettings->sandboxSeccompProgramPath);
        $this->assertSame(['--fsize=2048', '--nofile=1024', '--nproc=256'], $driveOfficeRenditionSettings->buildSandboxLimitArguments());
        $this->assertSame(DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SCRATCH_BYTES, DriveOfficeRenditionSettings::fromArray([])->sandboxScratchBytes);
    }

    public function testSingleTenantWithoutTheSandboxSettingIsUnchanged(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(static::SANDBOX_PROBLEM);
        $driveOfficeRenditionSettings = $this->getDriveOfficeRenditionsService()->getSettings();

        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_AUTO, $driveOfficeRenditionSettings->isolation);
        $this->assertTrue($driveOfficeRenditionSettings->enabled, 'the sandbox is asked only when the isolation requires it');
        $this->assertNull($driveOfficeRenditionSettings->converterSandboxProblem);
    }

    public function testSingleTenantSandboxFailsClosedWithoutTheSandbox(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.isolation', 'sandbox');
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(static::SANDBOX_PROBLEM);

        $driveOfficeRenditionSettings = $this->getDriveOfficeRenditionsService()->getSettings();
        $this->assertFalse($driveOfficeRenditionSettings->enabled);
        $this->assertSame(static::SANDBOX_PROBLEM, $driveOfficeRenditionSettings->converterSandboxProblem);
        $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, $this->getDriveTextMergeService()->mergeTexts("a\n", "b\n", "c\n")->outcome);
        try {
            $this->getDriveConverterIsolationService()->findIsolationLevel(DriveOfficeRenditionSettings::fromConfig());
            $this->fail('a conversion without the sandbox is refused');
        } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
            $this->assertSame(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $driveOfficeRenditionFailedException->reasonCode);
        }
    }

    public function testMultiTenantRendersOnlyInTheSandboxAndOnlyWhenItRuns(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['limits'] = ['renditionScratchBytes' => 3145728];
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.isolation', 'sameUid');
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(null);
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));

        $driveOfficeRenditionSettings = $this->getDriveOfficeRenditionsService()->getSettings();
        $this->assertTrue($driveOfficeRenditionSettings->enabled);
        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_SANDBOX, $driveOfficeRenditionSettings->isolation, 'the configured sameUid is replaced');
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $this->assertSame(DriveConverterRun::ISOLATION_LEVEL_SANDBOX, $driveConverterIsolationService->findIsolationLevel($driveOfficeRenditionSettings));
        $this->assertSame(3145728, $driveConverterIsolationService->findSandboxScratchBytes($driveOfficeRenditionSettings), 'the tenant\'s scratch');
        $jobWorkingDirectory = $driveConverterIsolationService->createJobWorkingDirectory('office-render');
        $this->assertSame(realpath($driveTenantContextService->getTemporaryDirectory()), realpath(dirname($jobWorkingDirectory)), 'below the tenant\'s own temp directory');
        $this->assertSame(0700, fileperms($jobWorkingDirectory) & 0777);
    }

    public function testACommandPrefixOrAnUnreadableSeccompProgramIsASandboxProblem(): void
    {
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(null);
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $this->assertNull($driveConverterIsolationService->findSandboxProblem(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'sandboxSeccompProgramPath' => ServerTestEnvironment::PLACEHOLDER_SECCOMP_PROGRAM_PATH])));
        $this->assertStringContainsString('commandPrefix', (string)$driveConverterIsolationService->findSandboxProblem(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'commandPrefix' => ['nice']])));
        $this->assertStringContainsString('sandboxSeccompProgramPath', (string)$driveConverterIsolationService->findSandboxProblem(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'sandboxSeccompProgramPath' => '/nonexistent/converter.bpf'])));
    }

    public function testMultiTenantModeRefusesTheSandboxWithoutItsSeccompProgram(): void
    {
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(null);
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $withoutProgram = DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'sandboxSeccompProgramPath' => '']);
        $this->assertNull($withoutProgram->sandboxSeccompProgramPath);
        $this->assertSame(DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, DriveOfficeRenditionSettings::fromArray([])->sandboxSeccompProgramPath, 'the image\'s program by default');
        $this->assertNull($driveConverterIsolationService->findSandboxProblem($withoutProgram), 'single-tenant may run the sandbox without a filter');
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertStringContainsString('sandboxSeccompProgramPath is empty', (string)$driveConverterIsolationService->findSandboxProblem($withoutProgram));
        $this->assertStringContainsString('names no readable file', (string)$driveConverterIsolationService->findSandboxProblem(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'sandboxSeccompProgramPath' => '/nonexistent/converter-sandbox.bpf'])));
        $this->assertNull($driveConverterIsolationService->findSandboxProblem(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'sandboxSeccompProgramPath' => ServerTestEnvironment::PLACEHOLDER_SECCOMP_PROGRAM_PATH])));
    }

    public function testTheSandboxBindsTheJobReadOnlyAndSizesItsTmpfs(): void
    {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox']);
        $isolatedSandboxSettings = $this->getDriveConverterIsolationService()->buildSandboxSettings(
            $driveOfficeRenditionSettings,
            '/tmp/drive/tenant-a/1/ddd-office-render-0123/',
            DriveConverterSandboxRequest::create(4194304, 1024)
        );
        $this->assertSame('/tmp/drive/tenant-a/1/ddd-office-render-0123', $isolatedSandboxSettings->readOnlyBindPaths[0], 'bound again read-only over Core\'s writable bind');
        $this->assertSame([], $isolatedSandboxSettings->readWriteBindPaths);
        $this->assertSame(4194304, $isolatedSandboxSettings->tmpfsSizeBytes);
    }

    public function testTheSandboxCommandSetsTheLimitsInsideIt(): void
    {
        if ((new ExecutableFinder())->find('prlimit') === null) {
            $this->markTestSkipped('prlimit (util-linux) is not installed');
        }
        $sandboxCommand = $this->getDriveConverterIsolationService()->buildSandboxCommand(
            DriveOfficeRenditionSettings::fromArray(['maxFileBytes' => 4096, 'maxOpenFiles' => 64, 'maxProcesses' => 32]),
            'sh',
            ['-c', 'echo merged'],
            DriveConverterSandboxRequest::create(1048576, 1024, null, null)
        );
        $this->assertStringEndsWith('/prlimit', $sandboxCommand[0]);
        $this->assertSame(['--fsize=4096', '--nofile=64', '--nproc=32', '--'], array_slice($sandboxCommand, 1, 4));
        $this->assertSame(DriveConverterIsolationService::SANDBOX_SCRIPT, $sandboxCommand[7]);
        $this->assertSame(['', ''], array_slice($sandboxCommand, 9, 2), 'no profile, the standard output is the result');
    }

    public function testAConverterCommandOutsideTheSandboxIsRefusedWhereTheSandboxIsRequired(): void
    {
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $sameUidSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'sameUid', 'converterRunnerBinary' => null]);
        $this->assertStringEndsWith('/sh', $driveConverterIsolationService->buildConverterCommand($sameUidSettings, DriveConverterRun::ISOLATION_LEVEL_SAME_UID, 'sh', [])[0], 'single-tenant without the sandbox: unchanged');
        $refusedCases = [
            'the sandbox level' => [$sameUidSettings, DriveConverterRun::ISOLATION_LEVEL_SANDBOX],
            'the sandbox setting' => [DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox']), DriveConverterRun::ISOLATION_LEVEL_SAME_UID],
        ];
        foreach ($refusedCases as $case => [$driveOfficeRenditionSettings, $isolationLevel]) {
            $this->assertConverterCommandRefused($driveOfficeRenditionSettings, $isolationLevel, $case);
        }
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertConverterCommandRefused($sameUidSettings, DriveConverterRun::ISOLATION_LEVEL_SAME_UID, 'multi-tenant mode');
        try {
            $this->getDriveOfficeRenditionsService()->createConvertProcess($sameUidSettings, '/tmp', '/tmp/source.docx', 'docx');
            $this->fail('the deprecated helper builds no converter outside the sandbox in multi-tenant mode');
        } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
            $this->assertSame(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $driveOfficeRenditionFailedException->reasonCode);
        }
    }

    public function testAWritableMountBesideTheJobsTmpIsASandboxProblem(): void
    {
        $mounts = ['--ro-bind', '/usr', '/usr', '--proc', '/proc', '--dev', '/dev', '--size', '4096', '--tmpfs', '/tmp', '--bind', '/job', '/job', '--ro-bind', '/job', '/job'];
        $remounts = ['--remount-ro', '/dev', '--remount-ro', '/'];
        $this->assertNull(DriveConverterIsolationService::findWritableMountProblem([...$mounts, ...$remounts, '--chdir', '/job'], 4096));
        $this->assertStringContainsString('leave / writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--chdir', '/job'], 4096), 'a Core without the remount');
        $this->assertStringContainsString('leave /dev writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--remount-ro', '/', '--chdir', '/job'], 4096));
        $this->assertNotNull(DriveConverterIsolationService::findWritableMountProblem([...$remounts, ...$mounts], 4096), 'a remount before a later mount does not cover it');
        $this->assertStringContainsString('/dev/shm', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--size', '65536', '--tmpfs', '/dev/shm', ...$remounts], 4096), 'no second tmpfs');
        $this->assertNotNull(DriveConverterIsolationService::findWritableMountProblem([...$mounts, ...$remounts], 8192), 'the /tmp of the job\'s size only');
        $this->assertStringContainsString('bind /var/tmp writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--bind', '/var/tmp', '/var/tmp', ...$remounts], 4096), 'a writable bind');
        $this->assertStringContainsString('bind /job writable', (string)DriveConverterIsolationService::findWritableMountProblem([...array_slice($mounts, 0, -3), ...$remounts], 4096), 'the job directory without its read-only bind');
        $this->assertNotNull(DriveConverterIsolationService::findWritableMountProblem(['--ro-bind', '/job', '/job', ...array_slice($mounts, 0, -3), ...$remounts], 4096), 'a read-only bind before the writable one does not cover it');
        $this->assertNotNull(DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--dev-bind', '/dev/sda', '/dev/sda', ...$remounts], 4096));
        $this->assertNull(DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--bind', '/var/out/', '/var/out/', ...$remounts], 4096, ['/var/out']), 'an allowed destination');
        $this->assertStringContainsString('bind /var/fd writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--bind-fd', '5', '/var/fd', ...$remounts], 4096));
        $this->assertStringContainsString('bind /usr writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--overlay-src', '/usr', '--overlay', '/var/rw', '/var/work', '/usr', ...$remounts], 4096));
        $this->assertStringContainsString('bind /opt writable', (string)DriveConverterIsolationService::findWritableMountProblem([...$mounts, '--overlay-src', '/opt', '--tmp-overlay', '/opt', ...$remounts], 4096));
    }

    public function testTheInstalledCoreRemountsTheSandboxReadOnly(): void
    {
        // the floor of mgamadeus/ddd: a Core whose sandbox leaves / or /dev writable keeps renditions and merges off
        $driveConverterSandboxRequest = DriveConverterSandboxRequest::create(4194304, 1024);
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox']);
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArguments(
            '/tmp/job',
            $this->getDriveConverterIsolationService()->buildSandboxSettings($driveOfficeRenditionSettings, '/tmp/job', $driveConverterSandboxRequest),
            false
        );
        $this->assertNull(DriveConverterIsolationService::findWritableMountProblem($bubblewrapArguments, 4194304));
    }

    public function testMergesRunWithTheirOwnAddressSpaceAndProcessCaps(): void
    {
        $driveTextMergeService = $this->getDriveTextMergeService();
        $sandboxMergeSettings = $driveTextMergeService->buildMergeSettings(DriveOfficeRenditionSettings::fromArray(['isolation' => 'sandbox', 'addressSpaceBytes' => null]));
        $this->assertSame(DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES, $sandboxMergeSettings->addressSpaceBytes);
        $this->assertSame(DriveTextMergeService::MERGE_SANDBOX_MAX_PROCESSES, $sandboxMergeSettings->maxProcesses);
        $runnerMergeSettings = $driveTextMergeService->buildMergeSettings(DriveOfficeRenditionSettings::fromArray(['isolation' => 'auto', 'maxProcesses' => 300]));
        $this->assertSame(DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES, $runnerMergeSettings->addressSpaceBytes);
        $this->assertSame(300, $runnerMergeSettings->maxProcesses, 'the runner counts the converter uid of the node: unchanged');
    }

    protected function assertConverterCommandRefused(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $isolationLevel, string $case): void
    {
        try {
            $this->getDriveConverterIsolationService()->buildConverterCommand($driveOfficeRenditionSettings, $isolationLevel, 'sh', []);
            $this->fail('no converter command outside the sandbox with ' . $case);
        } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
            $this->assertSame(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $driveOfficeRenditionFailedException->reasonCode, $case);
        }
    }

    protected function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $driveOfficeRenditionsService;
    }

    protected function getDriveTextMergeService(): DriveTextMergeService
    {
        /** @var DriveTextMergeService $driveTextMergeService */
        $driveTextMergeService = DDDService::instance()->getService(DriveTextMergeService::class);
        return $driveTextMergeService;
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Symfony\Commands\CloudDrive\DriveTenantsCheck;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Tests\CloudDriveServer\Support\WarningRecordingDriveTenantRegistryLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A skipped entry of the tenant file leaves a warning in the log (once per pod for one set of reasons, not per
 * request), and `app:drive:tenants:check` names it before a rollout.
 */
class DriveTenantSkippedEntryWarningTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected string $markerDirectory;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->markerDirectory = sys_get_temp_dir() . '/drive-tenants-warned-' . bin2hex(random_bytes(6));
        mkdir($this->markerDirectory, 0700, true);
        WarningRecordingDriveTenantRegistryLoader::$recordedLoadWarningLines = [];
        WarningRecordingDriveTenantRegistryLoader::$loadWarningsMarkerDirectory = $this->markerDirectory;
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        exec('rm -rf ' . escapeshellarg($this->markerDirectory));
    }

    public function testAShareOnAQueueWithoutListedConsumersIsLoggedOncePerPod(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        // drive_index is not in platform.consumers: 1 consumer, so no reserved share fits
        $this->tenantFileFixture->entriesById['tenant-b']['shares']['drive_index'] = ['reserved' => 1, 'burst' => 1];
        $this->tenantFileFixture->install();

        $driveTenantRegistry = WarningRecordingDriveTenantRegistryLoader::getCurrentRegistry(1000);

        $this->assertSame(['tenant-a'], $driveTenantRegistry->tenants->getIds());
        $this->assertSame([
            'WARNING clouddrive tenants: tenant entry tenant-b skipped: RESERVED_EXCEEDS_CONSUMERS, queue drive_index '
            . '(platform.consumers.drive_index is 1, 1 when not listed; the reserved shares of a queue sum to at most consumers - 1)',
        ], WarningRecordingDriveTenantRegistryLoader::$recordedLoadWarningLines);

        // another process of the pod (or the next request) loads the same file: no second line
        WarningRecordingDriveTenantRegistryLoader::forgetCurrentRegistry();
        WarningRecordingDriveTenantRegistryLoader::getCurrentRegistry(2000);
        $this->assertCount(1, WarningRecordingDriveTenantRegistryLoader::$recordedLoadWarningLines);

        // the platform lists the queue: served, nothing to say
        $this->tenantFileFixture->platform['consumers']['drive_index'] = 2;
        $this->tenantFileFixture->install();
        $this->assertSame(['tenant-a', 'tenant-b'], WarningRecordingDriveTenantRegistryLoader::getCurrentRegistry(3000)->tenants->getIds());
        $this->assertCount(1, WarningRecordingDriveTenantRegistryLoader::$recordedLoadWarningLines);

        // a new reason is a new set of lines: logged again
        $this->tenantFileFixture->entriesById['tenant-a']['unknownField'] = true;
        $this->tenantFileFixture->install();
        WarningRecordingDriveTenantRegistryLoader::getCurrentRegistry(4000);
        $this->assertSame(
            'WARNING clouddrive tenants: tenant entry tenant-a skipped: INVALID_ENTRY (unknown field unknownField)',
            WarningRecordingDriveTenantRegistryLoader::$recordedLoadWarningLines[1] ?? null
        );
    }

    public function testTheCheckCommandNamesEverySkippedEntryWithoutChangingTheRunningRegistry(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->entriesById['tenant-b']['shares']['drive_index'] = ['reserved' => 1, 'burst' => 1];
        $checkedFilePath = $this->markerDirectory . '/tenants-candidate.json';
        file_put_contents($checkedFilePath, $this->tenantFileFixture->buildFileContent());

        $commandTester = new CommandTester(new DriveTenantsCheck());
        $exitCode = $commandTester->execute(['file' => $checkedFilePath]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('1 entries served: tenant-a', $commandTester->getDisplay());
        $this->assertStringContainsString('tenant entry tenant-b skipped: RESERVED_EXCEEDS_CONSUMERS, queue drive_index (platform.consumers.drive_index is 1', $commandTester->getDisplay());
        $this->assertFalse(DriveTenantRegistryLoader::isMultiTenantMode(), 'the check points no process at the file');

        $this->tenantFileFixture->platform['consumers']['drive_index'] = 2;
        file_put_contents($checkedFilePath, $this->tenantFileFixture->buildFileContent());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['file' => $checkedFilePath]));
        $this->assertStringContainsString('No entry skipped.', $commandTester->getDisplay());

        $this->assertSame(Command::FAILURE, $commandTester->execute(['file' => $this->markerDirectory . '/missing.json']));
    }
}

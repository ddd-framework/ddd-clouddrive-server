<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * The settings of a tenant (plan §2.5, tests C-D5 and P-D1): allowlisted overrides on top of the platform's values,
 * capped where the platform sets a ceiling, and no setting read around {@see DriveServerSettings}.
 */
class DriveServerSettingsTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
    }

    /**
     * Reads that never take a tenant value (platform decisions a tenant must not change): the control store's
     * separate-server assertion, the queue settings (consumers and fairness are the platform's)
     */
    public const array PLATFORM_ONLY_SETTING_READS = [
        'Domain/CloudDrive/Services/Server/DriveControlStoreService.php self::SEPARATE_SERVER_ASSERTION_SETTING',
        'Domain/CloudDrive/Entities/Server/Queue/DriveQueueSettings.php self::SETTINGS_PATH',
    ];

    public function testCappedSettingWithoutAPlatformValueTakesNoTenantValue(): void
    {
        $this->assertNull(DriveServerSettings::buildEffectiveValue('maxBytesRead', null, 1000000000));
        $this->assertSame(500, DriveServerSettings::buildEffectiveValue('maxBytesRead', 500, 1000000000));
        $this->assertSame(100, DriveServerSettings::buildEffectiveValue('maxBytesRead', 500, 100));
    }

    public function testNoSettingIsReadAroundTheReader(): void
    {
        $sourceDirectory = dirname(__DIR__, 3) . '/src';
        $offendingLines = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sourceDirectory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->getExtension() !== 'php' || str_ends_with($fileInfo->getPathname(), '/Tenants/DriveServerSettings.php')) {
                continue;
            }
            $relativePath = substr($fileInfo->getPathname(), strlen($sourceDirectory) + 1);
            foreach (file($fileInfo->getPathname()) as $lineIndex => $line) {
                if (preg_match('/Config::get(Setting)?\(\s*([^)]*)\)/', $line, $matches) !== 1) {
                    continue;
                }
                $argument = trim($matches[2]);
                // a literal path outside the drive settings is fine; any other read (a drive path, a constant, a
                // variable) goes through the reader unless it is a platform-only setting named here
                $isOtherLiteralPath = preg_match('/^[\'"]/', $argument) === 1 && preg_match('/^[\'"]CloudDrive\.Server/', $argument) !== 1;
                if (!$isOtherLiteralPath && !in_array($relativePath . ' ' . $argument, self::PLATFORM_ONLY_SETTING_READS, true)) {
                    $offendingLines[] = $relativePath . ':' . ($lineIndex + 1);
                }
            }
        }
        $this->assertSame([], $offendingLines, 'a drive setting is read through DriveServerSettings::get() (the tenant overlay)');
    }

    public function testSingleTenantReadsThePlatformValues(): void
    {
        $this->assertSame(Config::get('CloudDrive.Server.settings.maxBytesRead'), DriveServerSettings::get('settings.maxBytesRead'));
        $this->assertSame(Config::get('CloudDrive.Server.spaceKinds'), DriveServerSettings::get('spaceKinds'));
    }

    public function testTenantOverridesAreAppliedCappedAndScoped(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $platformMaxBytesRead = (int)Config::get('CloudDrive.Server.settings.maxBytesRead');
        $platformArchiveMaxFiles = (int)Config::get('CloudDrive.Server.settings.archives.maxFiles');
        $this->tenantFileFixture->entriesById['tenant-a']['settings'] = [
            'accessEventRetentionDays' => 3,
            'maxBytesRead' => $platformMaxBytesRead * 10,
            'archives' => ['maxFiles' => 2],
            'spaceKinds' => ['tenantKind' => ['label' => 'Own']],
        ];
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();

        $this->assertSame(Config::get('CloudDrive.Server.settings.accessEventRetentionDays'), DriveServerSettings::get('settings.accessEventRetentionDays'), 'outside a tenant the platform value');

        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $this->assertSame(3, DriveServerSettings::get('settings.accessEventRetentionDays'));
        $this->assertSame($platformMaxBytesRead, DriveServerSettings::get('settings.maxBytesRead'), 'a capped setting never exceeds the platform value');
        $this->assertSame(min(2, $platformArchiveMaxFiles), DriveServerSettings::get('settings.archives')['maxFiles']);
        $this->assertSame(['tenantKind' => ['label' => 'Own']], DriveServerSettings::get('spaceKinds'));
        $this->assertSame(Config::get('CloudDrive.Server.settings.malwareScanner'), DriveServerSettings::get('settings.malwareScanner'));
        $driveTenantContextService->leaveTenant();

        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-b'));
        $this->assertSame(Config::get('CloudDrive.Server.settings.accessEventRetentionDays'), DriveServerSettings::get('settings.accessEventRetentionDays'), 'tenant b never sees tenant a\'s settings');
        $this->assertSame(Config::get('CloudDrive.Server.spaceKinds'), DriveServerSettings::get('spaceKinds'));
    }

    public function testRenditionsCanOnlyBeSwitchedOff(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['settings'] = ['officeRenditions' => ['enabled' => true]];
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', false);
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));

        $this->assertFalse(DriveServerSettings::get('settings.officeRenditions')['enabled'] ?? null);
    }
}

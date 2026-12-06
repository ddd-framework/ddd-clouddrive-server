<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSystemFolderSettingsList;
use PHPUnit\Framework\TestCase;

/** `DriveSystemFolderSettingsList::fromSystemFoldersConfig()`: `scan` and `expiryDays` per folder, old configs included */
class DriveSystemFolderSettingsTest extends TestCase
{
    public function testTheDefaultConfigurationScansAgentAndNotWork(): void
    {
        $driveSystemFolderSettingsList = DriveSystemFolderSettingsList::fromSystemFoldersConfig([
            'work' => ['expiryDays' => 7, 'scan' => false],
            '.agent' => ['expiryDays' => null, 'scan' => true],
        ]);
        $this->assertSame(['work', '.agent'], $driveSystemFolderSettingsList->getNames());
        $this->assertFalse($driveSystemFolderSettingsList->findByName('work')->scan);
        $this->assertSame(7, $driveSystemFolderSettingsList->findByName('work')->expiryDays);
        $this->assertTrue($driveSystemFolderSettingsList->findByName('.agent')->scan);
        $this->assertNull($driveSystemFolderSettingsList->findByName('.agent')->expiryDays);
    }

    public function testAnOldConfigurationWithoutScanKeepsNoScanExceptForAgent(): void
    {
        $driveSystemFolderSettingsList = DriveSystemFolderSettingsList::fromSystemFoldersConfig([
            'work' => ['expiryDays' => 7],
            'scratch' => [],
            '.agent' => ['expiryDays' => null],
        ]);
        $this->assertFalse($driveSystemFolderSettingsList->findByName('work')->scan, 'a 0.4.0 configuration: work stays unscanned');
        $this->assertFalse($driveSystemFolderSettingsList->findByName('scratch')->scan);
        $this->assertNull($driveSystemFolderSettingsList->findByName('scratch')->expiryDays);
        $this->assertTrue($driveSystemFolderSettingsList->findByName('.agent')->scan, '.agent is new: scanned unless switched off');
        $this->assertFalse(DriveSystemFolderSettingsList::fromSystemFoldersConfig(['.agent' => ['scan' => false]])->findByName('.agent')->scan, 'an explicit false wins');
    }
}

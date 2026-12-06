<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Domain\Base\Entities\ObjectSet;
use DDD\Infrastructure\Libs\Config;

/**
 * The system folders of `CloudDrive.Server.settings.systemFolders`: root folders of a space whose nodes are hidden,
 * not scanned and, with `expiryDays`, trashed by the maintenance once unchanged for that long (null: never).
 *
 * @property DriveSystemFolderSettings[] $elements
 * @method DriveSystemFolderSettings[] getElements()
 */
class DriveSystemFolderSettingsList extends ObjectSet
{
    /** The configured folders, in the order of the configuration; `expiryDays` missing or null = no expiry */
    public static function fromConfig(): static
    {
        $driveSystemFolderSettingsList = new static();
        $systemFolders = Config::get('CloudDrive.Server.settings.systemFolders');
        foreach (is_array($systemFolders) ? $systemFolders : [] as $folderName => $folderSettings) {
            $driveSystemFolderSettings = new DriveSystemFolderSettings();
            $driveSystemFolderSettings->name = (string)$folderName;
            $expiryDays = is_array($folderSettings) ? ($folderSettings['expiryDays'] ?? null) : null;
            $driveSystemFolderSettings->expiryDays = $expiryDays !== null ? (int)$expiryDays : null;
            $driveSystemFolderSettingsList->add($driveSystemFolderSettings);
        }
        return $driveSystemFolderSettingsList;
    }

    /** @return string[] The folder names */
    public function getNames(): array
    {
        return array_values(array_map(static fn(DriveSystemFolderSettings $driveSystemFolderSettings): string => $driveSystemFolderSettings->name, $this->getElements()));
    }

    /** The folder of this name (exact, as the drive compares a root folder's name with the configuration) */
    public function findByName(string $name): ?DriveSystemFolderSettings
    {
        foreach ($this->getElements() as $driveSystemFolderSettings) {
            if ($driveSystemFolderSettings->name === $name) {
                return $driveSystemFolderSettings;
            }
        }
        return null;
    }
}

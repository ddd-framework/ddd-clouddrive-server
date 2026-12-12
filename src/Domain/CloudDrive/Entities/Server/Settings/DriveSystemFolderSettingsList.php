<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\Base\Entities\ObjectSet;
use DDD\Infrastructure\Libs\Config;

/**
 * The system folders of `CloudDrive.Server.settings.systemFolders`: root folders of a space whose nodes are hidden,
 * scanned only with `scan` and, with `expiryDays`, trashed by the maintenance once unchanged for that long (null: never).
 *
 * @property DriveSystemFolderSettings[] $elements
 * @method DriveSystemFolderSettings[] getElements()
 */
class DriveSystemFolderSettingsList extends ObjectSet
{
    /**
     * The configured folders, in the order of the configuration; `expiryDays` missing or null = no expiry; `scan`
     * missing = not scanned, except the folders of {@see DriveSystemFolderSettings::DEFAULT_SCANNED_FOLDER_NAMES}
     */
    public static function fromConfig(): static
    {
        $systemFolders = DriveServerSettings::get('settings.systemFolders');
        return static::fromSystemFoldersConfig(is_array($systemFolders) ? $systemFolders : []);
    }

    /**
     * The folders of one `systemFolders` value (folder name => its options), by the rules of {@see fromConfig()}
     *
     * @param array<string|int, mixed> $systemFolders the configuration value, wrapped at once
     */
    public static function fromSystemFoldersConfig(array $systemFolders): static
    {
        $driveSystemFolderSettingsList = new static();
        foreach ($systemFolders as $folderName => $folderSettings) {
            $driveSystemFolderSettings = new DriveSystemFolderSettings();
            $driveSystemFolderSettings->name = (string)$folderName;
            $expiryDays = is_array($folderSettings) ? ($folderSettings['expiryDays'] ?? null) : null;
            $driveSystemFolderSettings->expiryDays = $expiryDays !== null ? (int)$expiryDays : null;
            $scan = is_array($folderSettings) ? ($folderSettings['scan'] ?? null) : null;
            $driveSystemFolderSettings->scan = $scan !== null
                ? (bool)$scan
                : in_array($driveSystemFolderSettings->name, DriveSystemFolderSettings::DEFAULT_SCANNED_FOLDER_NAMES, true);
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

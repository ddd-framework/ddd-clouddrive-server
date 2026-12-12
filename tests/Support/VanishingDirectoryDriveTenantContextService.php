<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;

/**
 * The tenant context of a web process whose directory listing is followed by the removal of one directory (another
 * process's job that ended while the scratch is measured): the seam of a concurrent removal.
 */
class VanishingDirectoryDriveTenantContextService extends WebProcessDriveTenantContextService
{
    /** @var string|null The directory removed right after it was listed (once) */
    public static ?string $directoryRemovedAfterListing = null;

    protected static function listDirectoryEntryNames(string $directory): array
    {
        $entryNames = parent::listDirectoryEntryNames($directory);
        if (static::$directoryRemovedAfterListing !== null && rtrim($directory, '/') === rtrim(static::$directoryRemovedAfterListing, '/')) {
            static::$directoryRemovedAfterListing = null;
            DriveTenantContextService::deleteDirectory($directory);
        }
        return $entryNames;
    }
}

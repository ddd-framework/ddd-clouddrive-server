<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyExportBundle;
use DDD\Domain\CloudDrive\Services\Server\DriveLegacyImportService;
use Doctrine\DBAL\Connection;

/** The legacy import with its marker check reachable from a test */
class ExposedDriveLegacyImportService extends DriveLegacyImportService
{
    public function isMarkerPresent(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle): bool
    {
        return $this->isMarkerOfBundlePresent($connection, $driveLegacyExportBundle);
    }
}

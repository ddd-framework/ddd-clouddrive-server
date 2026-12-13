<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The registry loader with its load warnings recorded instead of written to the log, and markers in a test directory */
#[Exclude]
class WarningRecordingDriveTenantRegistryLoader extends DriveTenantRegistryLoader
{
    /** @var string[] */
    public static array $recordedLoadWarningLines = [];

    public static string $loadWarningsMarkerDirectory = '';

    protected static function findLoadWarningsMarkerDirectory(): string
    {
        return static::$loadWarningsMarkerDirectory;
    }

    protected static function writeLoadWarningLine(string $loadWarningLine): void
    {
        static::$recordedLoadWarningLines[] = $loadWarningLine;
    }
}

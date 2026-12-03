<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Libs\Config;

/**
 * The limits of ZIP downloads, `CloudDrive.Server.settings.archives` (defaults here when a deployment's settings file
 * has no block), the two size limits overridable by env `CLOUDDRIVE_ARCHIVE_MAX_FILES` / `CLOUDDRIVE_ARCHIVE_MAX_BYTES`.
 */
class DriveArchiveSettings extends ValueObject
{
    public const string MAX_FILES_ENV_NAME = 'CLOUDDRIVE_ARCHIVE_MAX_FILES';
    public const string MAX_BYTES_ENV_NAME = 'CLOUDDRIVE_ARCHIVE_MAX_BYTES';

    public const int DEFAULT_MAX_FILES = 5000;
    public const int DEFAULT_MAX_TOTAL_BYTES = 10 * 1024 * 1024 * 1024;
    public const int DEFAULT_MAX_SELECTION = 500;
    public const int DEFAULT_LIFETIME_SECONDS = 900;
    public const string DEFAULT_SKIPPED_LIST_FILE_NAME = '_not-included.txt';

    public int $maxFiles = self::DEFAULT_MAX_FILES;

    public int $maxTotalBytes = self::DEFAULT_MAX_TOTAL_BYTES;

    public int $maxSelection = self::DEFAULT_MAX_SELECTION;

    public int $lifetimeSeconds = self::DEFAULT_LIFETIME_SECONDS;

    public string $skippedListFileName = self::DEFAULT_SKIPPED_LIST_FILE_NAME;

    /** @var int Lifetime of an archive token (E6), the delivery token's (`transfer.deliveryTokenLifetimeSeconds`) */
    public int $deliveryTokenLifetimeSeconds = 60;

    /** @var int Bytes read from the store per chunk (`transfer.streamChunkBytes`) */
    public int $streamChunkBytes = 1024 * 1024;

    public static function fromConfig(): static
    {
        $archivesConfig = Config::get('CloudDrive.Server.settings.archives');
        $archivesConfig = is_array($archivesConfig) ? $archivesConfig : [];
        $transferConfig = Config::get('CloudDrive.Server.settings.transfer');
        $transferConfig = is_array($transferConfig) ? $transferConfig : [];
        $driveArchiveSettings = new static();
        $maxFilesOverride = trim((string)(Config::getEnv(self::MAX_FILES_ENV_NAME) ?? ''));
        $maxBytesOverride = trim((string)(Config::getEnv(self::MAX_BYTES_ENV_NAME) ?? ''));
        $driveArchiveSettings->maxFiles = max(1, ctype_digit($maxFilesOverride) ? (int)$maxFilesOverride : (int)($archivesConfig['maxFiles'] ?? self::DEFAULT_MAX_FILES));
        $driveArchiveSettings->maxTotalBytes = max(1, ctype_digit($maxBytesOverride) ? (int)$maxBytesOverride : (int)($archivesConfig['maxTotalBytes'] ?? self::DEFAULT_MAX_TOTAL_BYTES));
        $driveArchiveSettings->maxSelection = max(1, (int)($archivesConfig['maxSelection'] ?? self::DEFAULT_MAX_SELECTION));
        $driveArchiveSettings->lifetimeSeconds = max(60, (int)($archivesConfig['lifetimeSeconds'] ?? self::DEFAULT_LIFETIME_SECONDS));
        $skippedListFileName = trim((string)($archivesConfig['skippedListFileName'] ?? ''));
        $driveArchiveSettings->skippedListFileName = $skippedListFileName !== '' ? $skippedListFileName : self::DEFAULT_SKIPPED_LIST_FILE_NAME;
        $driveArchiveSettings->deliveryTokenLifetimeSeconds = max(10, (int)($transferConfig['deliveryTokenLifetimeSeconds'] ?? 60));
        $driveArchiveSettings->streamChunkBytes = max(64 * 1024, (int)($transferConfig['streamChunkBytes'] ?? 1024 * 1024));
        return $driveArchiveSettings;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Uploads;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveTransferSettings as ClientDriveTransferSettings;
use DDD\Infrastructure\Libs\Config;

/**
 * {@see ClientDriveTransferSettings} read from the service's `CloudDrive.Server.settings.transfer` (the client's
 * `CloudDrive.settings` is the host's configuration). `contentUrlPrefix` is unused in the service (it
 * answers no URL); the byte routes sit below `contentPathPrefix` (`/drive-content`).
 */
class DriveTransferSettings extends ClientDriveTransferSettings
{
    public static function fromConfig(): static
    {
        $transferConfig = DriveServerSettings::get('settings.transfer');
        $transferConfig = is_array($transferConfig) ? $transferConfig : [];
        $driveTransferSettings = new static();
        $driveTransferSettings->partBytes = max(self::MIN_PART_BYTES, (int)($transferConfig['partBytes'] ?? self::DEFAULT_PART_BYTES));
        $driveTransferSettings->singlePartMaxBytes = max(0, (int)($transferConfig['singlePartMaxBytes'] ?? $driveTransferSettings->partBytes));
        $driveTransferSettings->tokenLifetimeSeconds = max(self::MIN_TOKEN_LIFETIME_SECONDS, (int)($transferConfig['tokenLifetimeSeconds'] ?? self::DEFAULT_TOKEN_LIFETIME_SECONDS));
        $driveTransferSettings->streamChunkBytes = max(8192, (int)($transferConfig['streamChunkBytes'] ?? self::DEFAULT_STREAM_CHUNK_BYTES));
        $driveTransferSettings->contentUrlPrefix = rtrim((string)($transferConfig['contentPathPrefix'] ?? '/drive-content'), '/');
        return $driveTransferSettings;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRenditionSettings as ClientDriveOfficeRenditionSettings;
use DDD\Infrastructure\Libs\Config;

/** {@see ClientDriveOfficeRenditionSettings} read from the service's `CloudDrive.Server.settings.officeRenditions` */
class DriveOfficeRenditionSettings extends ClientDriveOfficeRenditionSettings
{
    public static function fromConfig(): static
    {
        $renditionsConfig = Config::get('CloudDrive.Server.settings.officeRenditions');
        return static::fromArray(is_array($renditionsConfig) ? $renditionsConfig : []);
    }
}

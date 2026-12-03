<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;

/** E7: an entry the ZIP streams, with its released blob (null for a folder) */
class DriveArchiveStreamEntry extends ValueObject
{
    public DriveArchiveEntry $driveArchiveEntry;

    public ?DriveBlob $driveBlob = null;

    public static function create(DriveArchiveEntry $driveArchiveEntry, ?DriveBlob $driveBlob): static
    {
        $driveArchiveStreamEntry = new static();
        $driveArchiveStreamEntry->driveArchiveEntry = $driveArchiveEntry;
        $driveArchiveStreamEntry->driveBlob = $driveBlob;
        return $driveArchiveStreamEntry;
    }
}

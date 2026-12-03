<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A selected file the archive leaves out: its path inside the archive (or `#<id>` when it was not found), a reason
 * code ({@see \DDD\Domain\CloudDrive\Services\Server\DriveArchivesService::REASON_TEXTS}) and its sentence
 */
class DriveArchiveSkippedItem extends ValueObject
{
    public string $path = '';

    public string $reasonCode = '';

    public string $reason = '';

    public static function create(string $path, string $reasonCode, string $reason): static
    {
        $driveArchiveSkippedItem = new static();
        $driveArchiveSkippedItem->path = $path;
        $driveArchiveSkippedItem->reasonCode = $reasonCode;
        $driveArchiveSkippedItem->reason = $reason;
        return $driveArchiveSkippedItem;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->path . "\t" . $this->reasonCode);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/** Size and sha256 of an object as read from a store (streamed, never held in memory whole) */
class DriveStoredObjectDigest extends ValueObject
{
    public int $sizeBytes = 0;

    /** lowercase hex */
    public string $sha256 = '';

    public static function create(int $sizeBytes, string $sha256): static
    {
        $driveStoredObjectDigest = new static();
        $driveStoredObjectDigest->sizeBytes = $sizeBytes;
        $driveStoredObjectDigest->sha256 = $sha256;
        return $driveStoredObjectDigest;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->sha256 . ':' . $this->sizeBytes);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * How many files of one family a list holds under its filters except the families (C19): the number next to a type
 * filter of the file list. Pending client change: the client's `DriveFamilyCount`.
 */
class DriveFamilyCount extends ValueObject
{
    /** @var string A family of {@see DriveFileFamily::FAMILIES} */
    public string $family = '';

    /** @var int Live files of this family */
    public int $count = 0;

    public static function create(string $family, int $count): static
    {
        $driveFamilyCount = new static();
        $driveFamilyCount->family = $family;
        $driveFamilyCount->count = $count;
        return $driveFamilyCount;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->family);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;

/** What K1 found or created: the space and whether it was created by this call */
class DriveSpaceEnsureResult extends ValueObject
{
    public DriveSpace $driveSpace;

    public bool $isCreated = false;

    public static function create(DriveSpace $driveSpace, bool $isCreated): static
    {
        $driveSpaceEnsureResult = new static();
        $driveSpaceEnsureResult->driveSpace = $driveSpace;
        $driveSpaceEnsureResult->isCreated = $isCreated;
        return $driveSpaceEnsureResult;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveSpace->id ?? ''));
    }
}

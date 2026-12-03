<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Trash;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;

/**
 * The spaces one answer of the trash over every space (C20) covers
 * (`DriveTrashAcrossSpacesService::findCoveredSpaces()`): readable by the caller, not external, at most
 * `DriveTrashAcrossSpacesService::MAX_SPACES`; `isCut` when the caller reads more (the answer covers the first ones by id)
 */
class DriveTrashCoveredSpaces extends ValueObject
{
    public DriveSpaces $driveSpaces;

    /** @var bool The caller reads more spaces than one answer covers */
    public bool $isCut = false;

    public static function create(DriveSpaces $driveSpaces, bool $isCut): static
    {
        $driveTrashCoveredSpaces = new static();
        $driveTrashCoveredSpaces->driveSpaces = $driveSpaces;
        $driveTrashCoveredSpaces->isCut = $isCut;
        return $driveTrashCoveredSpaces;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Trash;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;

/**
 * One page of the trash over every space (C20) (`DriveTrashAcrossSpacesService::findEntries()`): its entries, most
 * recently trashed first, and the keyset cursor of the next page (null when no next entry exists: never an empty last
 * page)
 */
class DriveTrashEntriesPage extends ValueObject
{
    public DriveTrashEntries $driveTrashEntries;

    /** @var string|null The cursor after the page's last entry; null on the last page */
    public ?string $nextCursor = null;

    public static function create(DriveTrashEntries $driveTrashEntries, ?string $nextCursor): static
    {
        $driveTrashEntriesPage = new static();
        $driveTrashEntriesPage->driveTrashEntries = $driveTrashEntries;
        $driveTrashEntriesPage->nextCursor = $nextCursor;
        return $driveTrashEntriesPage;
    }
}

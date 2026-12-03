<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Trash;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Where a page of the trash over every space (C20) continues: the keyset of the previous page's last entry, read from
 * its cursor (`DriveTrashAcrossSpacesService::parseKeysetCursor()`). Entries after it are trashed earlier, or at the
 * same time with a later kind or a lower id.
 */
class DriveTrashPagePosition extends ValueObject
{
    /** @var string When the last entry was trashed, as stored (to the microsecond) */
    public string $trashedAt = '';

    /** @var string Its kind: `DriveTrashEntry::KIND_NODE` or `KIND_VERSION` */
    public string $kind = '';

    public int $id = 0;

    public static function create(string $trashedAt, string $kind, int $id): static
    {
        $driveTrashPagePosition = new static();
        $driveTrashPagePosition->trashedAt = $trashedAt;
        $driveTrashPagePosition->kind = $kind;
        $driveTrashPagePosition->id = $id;
        return $driveTrashPagePosition;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->trashedAt . '|' . $this->kind . '|' . $this->id);
    }
}

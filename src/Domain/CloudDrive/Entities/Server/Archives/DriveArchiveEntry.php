<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One entry of a prepared archive: a folder (`path` ends with `/`) or a file with its released blob. Stored compactly
 * in {@see DriveArchive::$entries} by {@see DriveArchiveEntries::toStoredJson()}.
 */
class DriveArchiveEntry extends ValueObject
{
    public string $path = '';

    public bool $isFolder = false;

    public ?int $driveBlobId = null;

    public ?int $driveNodeId = null;

    public int $sizeBytes = 0;

    /** @var int|null Unix time of the last change, the ZIP entry's time */
    public ?int $modifiedAt = null;

    public static function createFolder(string $path): static
    {
        $driveArchiveEntry = new static();
        $driveArchiveEntry->path = rtrim($path, '/') . '/';
        $driveArchiveEntry->isFolder = true;
        return $driveArchiveEntry;
    }

    public static function createFile(string $path, int $driveBlobId, ?int $driveNodeId, int $sizeBytes, ?int $modifiedAt): static
    {
        $driveArchiveEntry = new static();
        $driveArchiveEntry->path = $path;
        $driveArchiveEntry->driveBlobId = $driveBlobId;
        $driveArchiveEntry->driveNodeId = $driveNodeId;
        $driveArchiveEntry->sizeBytes = $sizeBytes;
        $driveArchiveEntry->modifiedAt = $modifiedAt;
        return $driveArchiveEntry;
    }
}

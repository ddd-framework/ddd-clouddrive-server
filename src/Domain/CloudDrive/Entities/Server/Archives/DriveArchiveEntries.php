<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The entries of a prepared archive in their order, stored compactly in {@see DriveArchive::$entries} (`p` path, `d`
 * folder, `b` blob, `n` node, `s` size, `m` modified)
 *
 * @property DriveArchiveEntry[] $elements
 * @method DriveArchiveEntry[] getElements()
 * @method DriveArchiveEntry|null first()
 */
class DriveArchiveEntries extends ObjectSet
{
    public function toStoredJson(): string
    {
        $rows = [];
        foreach ($this->getElements() as $driveArchiveEntry) {
            $rows[] = $driveArchiveEntry->isFolder
                ? ['p' => $driveArchiveEntry->path, 'd' => 1]
                : ['p' => $driveArchiveEntry->path, 'b' => $driveArchiveEntry->driveBlobId, 'n' => $driveArchiveEntry->driveNodeId, 's' => $driveArchiveEntry->sizeBytes, 'm' => $driveArchiveEntry->modifiedAt];
        }
        return (string)json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function fromStoredJson(string $json): static
    {
        $driveArchiveEntries = new static();
        $rows = $json !== '' ? json_decode($json, true) : [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !is_string($row['p'] ?? null)) {
                continue;
            }
            $driveArchiveEntry = ($row['d'] ?? 0) === 1
                ? DriveArchiveEntry::createFolder($row['p'])
                : DriveArchiveEntry::createFile($row['p'], (int)($row['b'] ?? 0), isset($row['n']) ? (int)$row['n'] : null, (int)($row['s'] ?? 0), isset($row['m']) ? (int)$row['m'] : null);
            $driveArchiveEntries->add($driveArchiveEntry);
        }
        return $driveArchiveEntries;
    }
}

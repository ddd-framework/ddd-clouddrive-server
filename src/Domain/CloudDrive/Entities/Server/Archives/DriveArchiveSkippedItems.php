<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveArchiveSkippedItem[] $elements
 * @method DriveArchiveSkippedItem[] getElements()
 * @method DriveArchiveSkippedItem|null first()
 */
class DriveArchiveSkippedItems extends ObjectSet
{
    public function toStoredJson(): string
    {
        $rows = [];
        foreach ($this->getElements() as $driveArchiveSkippedItem) {
            $rows[] = ['p' => $driveArchiveSkippedItem->path, 'c' => $driveArchiveSkippedItem->reasonCode, 'r' => $driveArchiveSkippedItem->reason];
        }
        return (string)json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function fromStoredJson(string $json): static
    {
        $driveArchiveSkippedItems = new static();
        $rows = $json !== '' ? json_decode($json, true) : [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['p'] ?? null)) {
                $driveArchiveSkippedItem = DriveArchiveSkippedItem::create($row['p'], (string)($row['c'] ?? ''), (string)($row['r'] ?? ''));
                $driveArchiveSkippedItems->add($driveArchiveSkippedItem);
            }
        }
        return $driveArchiveSkippedItems;
    }
}

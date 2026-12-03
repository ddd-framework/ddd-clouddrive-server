<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The file count of every family of a list (C19), in the order of {@see DriveFileFamily::FAMILIES}, families without
 * files included (count 0)
 *
 * @property DriveFamilyCount[] $elements
 * @method DriveFamilyCount[] getElements()
 * @method DriveFamilyCount|null getByUniqueKey(string $uniqueKey)
 */
class DriveFamilyCounts extends ObjectSet
{
    /**
     * @var int Folders of the list (no family; a family filter leaves them out). Protected: the set serializes as its
     * elements only; the answer carries the totals beside it (`DriveFamilyCountsGetResponseDto`)
     */
    protected int $folderCount = 0;

    /** Files of the list: the sum of the counts */
    public function getFileCount(): int
    {
        $fileCount = 0;
        foreach ($this->getElements() as $driveFamilyCount) {
            $fileCount += (int)$driveFamilyCount->count;
        }
        return $fileCount;
    }

    public function getFolderCount(): int
    {
        return $this->folderCount;
    }

    public function setFolderCount(int $folderCount): void
    {
        $this->folderCount = $folderCount;
    }
}

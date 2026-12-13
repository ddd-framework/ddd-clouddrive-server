<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The files of some spaces whose index work is still owed (a PENDING or RUNNING index task): a search over them
 * answers `contentIndexPendingFileCount` (words or meaning owed) and `contentWordsPendingFileCount` (words owed: not
 * yet found by their words), so a fresh upload that is not found yet is explained
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService::countPendingFilesOfSpaces()})
 */
class DriveIndexPendingFileCounts extends ValueObject
{
    /** @var int Files with a NODE or CONTENT task waiting or running */
    public int $pendingFileCount = 0;

    /** @var int Of them, files with a NODE task: their words are not in the index yet */
    public int $wordsPendingFileCount = 0;

    public static function create(int $pendingFileCount, int $wordsPendingFileCount): static
    {
        $driveIndexPendingFileCounts = new static();
        $driveIndexPendingFileCounts->pendingFileCount = $pendingFileCount;
        $driveIndexPendingFileCounts->wordsPendingFileCount = $wordsPendingFileCount;
        return $driveIndexPendingFileCounts;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->pendingFileCount . ':' . $this->wordsPendingFileCount);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The tasks of the content index by state, and the age of the oldest in seconds (the status of the index); the
 * waiting tasks of changes and of owed passage vectors.
 */
class DriveIndexTaskCounts extends ValueObject
{
    public bool $isTablePresent = true;

    public int $pendingCount = 0;

    public int $runningCount = 0;

    public int $failedCount = 0;

    public int $oldestAgeSeconds = 0;

    /** @var int Waiting tasks of changes (priority above a backfill's, the passages they owe included); 0 without the priority column */
    public int $pendingChangeCount = 0;

    /** @var int Seconds the oldest waiting task of a change waits: how long a new upload takes to be found */
    public int $oldestChangeAgeSeconds = 0;

    /** @var int Waiting tasks of owed passage vectors (scope `CONTENT`) */
    public int $pendingContentCount = 0;

    /** @var DriveIndexTaskFailureCounts|null The FAILED tasks by reason code (null without a FAILED task) */
    public ?DriveIndexTaskFailureCounts $failureCounts = null;

    /** The FAILED tasks by reason code; empty without one */
    public function getFailureCounts(): DriveIndexTaskFailureCounts
    {
        return $this->failureCounts ?? new DriveIndexTaskFailureCounts();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('driveIndexTaskCounts');
    }
}

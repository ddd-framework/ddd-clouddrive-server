<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What one compaction of the `drive_index` queue did
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService::compactIndexQueue()}): undelivered jobs whose
 * task is gone or not PENDING deleted, of a PENDING task's jobs one kept. On a dry run the counts are what a real run
 * would do.
 */
class DriveIndexQueueCompaction extends ValueObject
{
    public bool $isDryRun = false;

    /** @var int Undelivered `drive_index` jobs read */
    public int $checkedJobCount = 0;

    /** @var int Jobs whose task id could not be read (left as they are) */
    public int $unreadableJobCount = 0;

    /** @var int Jobs deleted: their task no longer exists */
    public int $deletedJobsOfMissingTaskCount = 0;

    /** @var int Jobs deleted: their task is RUNNING or FAILED (a running task sends its own next job) */
    public int $deletedJobsOfTaskNotPendingCount = 0;

    /** @var int Jobs deleted: a further job of a PENDING task that keeps one */
    public int $deletedDuplicateJobCount = 0;

    /** @var int Jobs kept: one per PENDING task, and those younger than the settling time */
    public int $keptJobCount = 0;

    /** @var bool The run stopped at its limit of deletions: the next run goes on */
    public bool $isLimitReached = false;

    public function getDeletedJobCount(): int
    {
        return $this->deletedJobsOfMissingTaskCount + $this->deletedJobsOfTaskNotPendingCount + $this->deletedDuplicateJobCount;
    }

    public function hasWork(): bool
    {
        return $this->getDeletedJobCount() > 0;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

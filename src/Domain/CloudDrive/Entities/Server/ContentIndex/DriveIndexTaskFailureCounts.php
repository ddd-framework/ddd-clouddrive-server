<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The FAILED index tasks by reason code ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService::countFailedTasksByReason()}):
 * what the maintenance still retries and what is final.
 *
 * @property DriveIndexTaskFailureCount[] $elements
 * @method DriveIndexTaskFailureCount[] getElements()
 * @method DriveIndexTaskFailureCount|null getByUniqueKey(string $uniqueKey)
 */
class DriveIndexTaskFailureCounts extends ObjectSet
{
    /** FAILED tasks of a cause outside the file: the maintenance retries them after `heal.retryPauseHours` */
    public function countAwaitingRetry(): int
    {
        $taskCount = 0;
        foreach ($this->getElements() as $driveIndexTaskFailureCount) {
            $taskCount += $driveIndexTaskFailureCount->isFinal ? 0 : $driveIndexTaskFailureCount->taskCount;
        }
        return $taskCount;
    }

    /** FAILED tasks the maintenance no longer retries */
    public function countFinal(): int
    {
        $taskCount = 0;
        foreach ($this->getElements() as $driveIndexTaskFailureCount) {
            $taskCount += $driveIndexTaskFailureCount->isFinal ? $driveIndexTaskFailureCount->taskCount : 0;
        }
        return $taskCount;
    }

    /** The FAILED tasks of one reason code (0 without such a task) */
    public function countOfReason(string $reasonCode): int
    {
        return $this->getByUniqueKey(DriveIndexTaskFailureCount::uniqueKeyStatic($reasonCode))?->taskCount ?? 0;
    }
}

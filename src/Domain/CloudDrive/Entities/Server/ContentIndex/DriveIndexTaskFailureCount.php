<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The FAILED index tasks of one reason code (the code at the start of {@see DriveIndexTask::$lastErrorCode}): a cause
 * outside the file ({@see DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES}) waits for the maintenance's retry, every other
 * code is final — `RETRIES_EXHAUSTED` (retried `heal.maxRetries` times without success), `FAILED` (the task's own work
 * threw: the file, or a fault of the service).
 */
class DriveIndexTaskFailureCount extends ValueObject
{
    public string $reasonCode = '';

    /** @var bool Whether the maintenance no longer retries these tasks */
    public bool $isFinal = true;

    public int $taskCount = 0;

    public static function create(string $reasonCode, int $taskCount): static
    {
        $driveIndexTaskFailureCount = new static();
        $driveIndexTaskFailureCount->reasonCode = $reasonCode;
        $driveIndexTaskFailureCount->isFinal = !in_array($reasonCode, DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES, true);
        $driveIndexTaskFailureCount->taskCount = $taskCount;
        return $driveIndexTaskFailureCount;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->reasonCode);
    }
}

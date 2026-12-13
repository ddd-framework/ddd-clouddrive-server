<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What one maintenance run did with the FAILED index tasks
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService::retryFailedTasksOfOutsideCauses()}): those of
 * a cause outside the file put back after the pause, those retried `heal.maxRetries` times marked final
 * (`RETRIES_EXHAUSTED`). On a dry run the counts are what a real run would do.
 */
class DriveIndexFailedTaskRetries extends ValueObject
{
    public bool $isDryRun = false;

    /** @var int Tasks put back to PENDING (their job sent) */
    public int $retriedTaskCount = 0;

    /** @var int Tasks marked final: `RETRIES_EXHAUSTED` */
    public int $finalTaskCount = 0;

    public function hasWork(): bool
    {
        return $this->retriedTaskCount + $this->finalTaskCount > 0;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

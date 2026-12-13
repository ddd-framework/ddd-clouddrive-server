<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The tasks of the content index by state, and the age of the oldest in seconds (the status of the index).
 */
class DriveIndexTaskCounts extends ValueObject
{
    public bool $isTablePresent = true;

    public int $pendingCount = 0;

    public int $runningCount = 0;

    public int $failedCount = 0;

    public int $oldestAgeSeconds = 0;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('driveIndexTaskCounts');
    }
}

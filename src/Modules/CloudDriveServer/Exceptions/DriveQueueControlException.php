<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * An event of the job queue's control (docs/operations.md › Job queue) written to the issues log: the control store
 * unavailable, a row moved to `drive_failed` undecoded, a consumer child killed at a deadline, an isolation failure.
 * Logged, never thrown to a caller.
 */
class DriveQueueControlException extends InternalErrorException
{
    public static function withMessage(string $message): static
    {
        return new static($message);
    }
}

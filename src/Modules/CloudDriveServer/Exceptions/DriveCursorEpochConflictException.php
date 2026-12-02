<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

/**
 * 409 `CURSOR_FROM_OTHER_EPOCH` on J1 (docs/api.md 3.4): the cursor is of another epoch of the drive database or lies
 * beyond its newest transaction. `epoch` names the current epoch, the one the host starts over with.
 *
 * @phpstan-consistent-constructor
 */
class DriveCursorEpochConflictException extends DriveServiceConflictException
{
    /** @var string|null The feed's current epoch */
    public ?string $epoch = null;

    public static function ofEpoch(string $currentEpoch, string $message): static
    {
        $exception = static::withReason(DriveReasonCodes::CURSOR_FROM_OTHER_EPOCH, $message);
        $exception->epoch = $currentEpoch;
        return $exception;
    }
}

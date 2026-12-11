<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use RuntimeException;

/**
 * A Symfony command for the failure transport that would bypass the drive queue's control on `drive_failed`
 * (`messenger:failed:remove`: a deleted row without a ledger entry). The console ends with exit
 * {@see EXIT_CODE} and names the drive's command (docs/operations.md › Job queue › Failed jobs).
 */
class DriveFailedQueueCommandRefusedException extends RuntimeException
{
    /** sysexits EX_SOFTWARE, as for `messenger:failed:retry` */
    public const int EXIT_CODE = 70;

    public static function forCommand(string $refusedCommandName, string $driveCommandName): static
    {
        return new static("{$refusedCommandName} cannot handle a drive job in drive_failed (its uuid would get no ledger entry); use {$driveCommandName}", self::EXIT_CODE);
    }
}

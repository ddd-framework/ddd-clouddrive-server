<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use Throwable;

/**
 * 503 `DATABASE_CONTENTION` with `Retry-After: 1`: a write lost a deadlock or a serialization conflict against writes
 * running at the same moment on every try the service made ({@see \DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService::runRetryingOnContention()}).
 * Nothing of it was saved, its operation key is free again: the same call can be sent again.
 */
class DriveDatabaseContentionException extends DriveServiceUnavailableException
{
    public ?string $reasonCode = DriveReasonCodes::DATABASE_CONTENTION;

    /** The answer to a write that lost on every try; the database's failure is kept as the previous throwable (logs only) */
    public static function forLostContention(Throwable $contentionFailure): static
    {
        $exceptionDetails = null;
        return new static('The write met other writes at the same moment and was not saved; send it again.', $exceptionDetails, $contentionFailure);
    }
}

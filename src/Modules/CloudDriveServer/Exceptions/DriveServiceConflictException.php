<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\ConflictException;

/**
 * 409 an operation key in use or bound to another request, a node held by a prepared transfer, a transfer not prepared. The answer is the DDD exception body with `reasonCode`.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceConflictException extends ConflictException
{
    /** @var string|null The API's code of the refusal (docs/api.md) */
    public ?string $reasonCode = null;

    public static function withReason(string $reasonCode, string $message): static
    {
        $exception = new static($message);
        $exception->reasonCode = $reasonCode;
        return $exception;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * 403 a READ_ONLY credential on a mutating route, a USER call on a SYSTEM route, a token that is not valid, a missing right. The answer is the DDD exception body with `reasonCode`.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceForbiddenException extends ForbiddenException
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

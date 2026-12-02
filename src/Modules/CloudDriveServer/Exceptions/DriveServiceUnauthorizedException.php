<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\UnauthorizedException;

/**
 * 401 the credential or the call context is missing or invalid (docs/api.md 1.2, 1.3). The answer is the DDD exception body with `reasonCode`.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceUnauthorizedException extends UnauthorizedException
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

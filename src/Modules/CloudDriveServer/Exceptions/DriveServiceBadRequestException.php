<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * 400 a request the API refuses (operation key missing, token too long, an EXTERNAL blob on F2 …). The answer is the DDD exception body with `reasonCode`.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceBadRequestException extends BadRequestException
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

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * 404 with a reason the caller can tell apart from "unknown or not readable": the content of a version is missing from
 * the store, or larger than the read takes. The answer is the DDD exception body with `reasonCode`.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceNotFoundException extends NotFoundException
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

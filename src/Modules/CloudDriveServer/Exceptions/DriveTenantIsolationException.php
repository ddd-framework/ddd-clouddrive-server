<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use RuntimeException;

/**
 * Multi-tenant mode: a tenant binding does not hold — no tenant is active where one must be, another tenant is active
 * than the one a request, token, queue receipt or credential belongs to, or a tenant is entered while another one is.
 * Never answered with its message (a platform failure: the request answers 500, a consumer ends with exit 70).
 */
class DriveTenantIsolationException extends RuntimeException
{
    public static function withMessage(string $message): static
    {
        return new static($message);
    }
}

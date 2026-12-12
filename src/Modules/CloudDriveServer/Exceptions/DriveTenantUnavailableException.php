<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

/**
 * 503 `TENANT_UNAVAILABLE` (docs/api.md 2): multi-tenant mode, the caller's own tenant cannot be served now — its
 * breaker is open, or its secrets do not match its entry yet. Answered only to a caller of that tenant; the message
 * names no other tenant, no secret file and no path.
 */
class DriveTenantUnavailableException extends DriveServiceUnavailableException
{
    public ?string $reasonCode = DriveReasonCodes::TENANT_UNAVAILABLE;

    /** The `Retry-After` of the answer: about one probe interval of the breaker */
    public const int RETRY_AFTER_SECONDS = 10;

    public static function forCaller(): static
    {
        return new static('The drive service cannot serve this deployment right now; retry later.');
    }
}

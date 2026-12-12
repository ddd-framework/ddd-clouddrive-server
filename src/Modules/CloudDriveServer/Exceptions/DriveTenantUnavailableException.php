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

    /**
     * The platform's control store could not answer (a stall, an outage), not the tenant's own resources: it never
     * counts for the tenant's breaker
     */
    public bool $isPlatformCause = false;

    public static function forCaller(): static
    {
        return new static('The drive service cannot serve this deployment right now; retry later.');
    }

    /** The same answer to the caller; the cause is the control store, so no breaker counts it */
    public static function forPlatformCause(): static
    {
        $driveTenantUnavailableException = static::forCaller();
        $driveTenantUnavailableException->isPlatformCause = true;
        return $driveTenantUnavailableException;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * `limits.requestsPerMinute` of a tenant, per pod (docs/operations.md › Tenants › Limits): a counter per tenant and
 * minute in the gateway pool's APCu, checked at the admission. Without APCu (or without a limit) every request passes:
 * the tenant's web slots still bound it.
 */
#[Exclude]
class DriveTenantRequestRate
{
    public const string KEY_PREFIX = 'clouddrive.platform.rate.';

    /** Counts this request and answers whether it is within the tenant's requests of the current minute */
    public static function countAndCheck(string $tenantId, ?int $requestsPerMinute, ?int $now = null): bool
    {
        if ($requestsPerMinute === null || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return true;
        }
        $minute = intdiv($now ?? time(), 60);
        $key = self::KEY_PREFIX . $tenantId . '.' . $minute;
        apcu_add($key, 0, 120);
        $count = apcu_inc($key);
        return $count === false || $count <= $requestsPerMinute;
    }

    /** The seconds until the next minute of the counter starts (1 to 60): the `Retry-After` of a rate refusal */
    public static function findSecondsUntilNextMinute(?int $now = null): int
    {
        return 60 - (($now ?? time()) % 60);
    }
}

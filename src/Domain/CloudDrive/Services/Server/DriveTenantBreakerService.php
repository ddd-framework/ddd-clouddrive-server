<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use Throwable;

/**
 * The breaker of a tenant (docs/operations.md › Tenants › Breaker): {@see FAILURE_THRESHOLD} failures of its own
 * resources (database not reachable, secrets that do not match their generation, store refusals) within
 * {@see FAILURE_WINDOW_SECONDS} open it for {@see OPEN_SECONDS}; while it is open the tenant's calls end 503
 * `TENANT_UNAVAILABLE` and its jobs are not taken, so one broken tenant holds no slot, consumer or connection the
 * others need. When the open time is over the next call or job is the probe: it closes the breaker by succeeding, or
 * opens it again by failing.
 *
 * The state is platform state of the pod's cache (counters and flags by tenant id, no secret, no tenant data), never a
 * tenant's: keys `clouddrive.platform.breaker.<tenant>`. A cache without counters (APCu switched off in a CLI process)
 * has no breaker: every call is tried.
 */
class DriveTenantBreakerService extends Service
{
    public const int FAILURE_THRESHOLD = 3;

    public const int FAILURE_WINDOW_SECONDS = 60;

    public const int OPEN_SECONDS = 30;

    public const string KEY_PREFIX = 'clouddrive.platform.breaker.';

    public function isOpen(DriveTenant $driveTenant): bool
    {
        try {
            return Cache::instance()->get(static::buildOpenKey($driveTenant->id)) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Counts a failure of the tenant's own resources; the threshold opens the breaker */
    public function recordFailure(DriveTenant $driveTenant): void
    {
        try {
            $cache = Cache::instance();
            if (!$cache->canCount()) {
                return;
            }
            $failureCount = $cache->increment(static::buildFailureKey($driveTenant->id), 1, self::FAILURE_WINDOW_SECONDS);
            if ($failureCount >= self::FAILURE_THRESHOLD) {
                $cache->set(static::buildOpenKey($driveTenant->id), true, self::OPEN_SECONDS);
                $cache->deleteCounter(static::buildFailureKey($driveTenant->id));
            }
        } catch (Throwable) {
            // no breaker without a cache: the call is tried
        }
    }

    /** Closes the breaker (an operator command, a probe that succeeded) */
    public function close(DriveTenant $driveTenant): void
    {
        try {
            $cache = Cache::instance();
            $cache->delete(static::buildOpenKey($driveTenant->id));
            if ($cache->canCount()) {
                $cache->deleteCounter(static::buildFailureKey($driveTenant->id));
            }
        } catch (Throwable) {
        }
    }

    public static function buildOpenKey(string $tenantId): string
    {
        return self::KEY_PREFIX . 'open.' . $tenantId;
    }

    public static function buildFailureKey(string $tenantId): string
    {
        return self::KEY_PREFIX . 'failures.' . $tenantId;
    }
}

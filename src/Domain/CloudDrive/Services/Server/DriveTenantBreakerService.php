<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The breaker of a tenant (docs/operations.md › Tenants › Breaker and prober, plan §3.3.1b): {@see FAILURE_THRESHOLD} failures of
 * its own resources (database not reachable, secrets that do not match, an enter that fails) within
 * {@see FAILURE_WINDOW_SECONDS} open it. While it is open the tenant's calls end 503 `TENANT_UNAVAILABLE` without
 * connecting and its jobs are not taken. It closes only by a successful half-open probe of the prober loop
 * (`app:drive:tenants:probe`, a subprocess per tenant with a hard deadline), never by a call or a consumer: the first
 * probe after {@see FIRST_PROBE_SECONDS}, then doubled per failed probe up to {@see MAX_PROBE_SECONDS}.
 *
 * The control store holds the state (authoritative for every pod). A pod trusts its mirror (in process, and the cache
 * on a web pod) for {@see MIRROR_SECONDS}, then reads the store again; a lost mirror is read again from the store, so
 * cache loss never closes a breaker. While the store cannot be read, the last state read is served for at most
 * {@see STALE_SERVING_SETTING} seconds after it was read (default {@see DEFAULT_STALE_SERVING_SECONDS}, plan §3.3.16);
 * after that, and with no state read at all, the breaker reads as open (fail closed). Keys
 * `clouddrive.platform.breaker.<tenant>` (platform state, no secret, no tenant data).
 */
class DriveTenantBreakerService extends Service
{
    public const int FAILURE_THRESHOLD = 3;

    public const int FAILURE_WINDOW_SECONDS = 60;

    public const int FIRST_PROBE_SECONDS = 30;

    public const int MAX_PROBE_SECONDS = 1800;

    public const int MIRROR_SECONDS = 5;

    public const string KEY_PREFIX = 'clouddrive.platform.breaker.';

    /** Seconds the last state read is served while the control store cannot be read */
    public const string STALE_SERVING_SETTING = 'settings.tenants.breakerStaleServingSeconds';

    public const int DEFAULT_STALE_SERVING_SECONDS = 300;

    /** @var DriveTenantBreakerState[] the last state read per tenant id (in-process mirror) */
    protected array $statesByTenantId = [];

    public function isOpen(DriveTenant $driveTenant): bool
    {
        return $this->findState($driveTenant->id)->isOpen;
    }

    /**
     * The state of a tenant's breaker: the in-process or cache mirror while fresh, else the control store. A store
     * that cannot be read keeps the last state read (in process or cache) while it is younger than the stale-serving
     * bound, and reads as open after that or when none was read (fail closed: a tenant is not served on a breaker
     * nobody has read for longer than the bound).
     */
    public function findState(string $tenantId): DriveTenantBreakerState
    {
        $now = time();
        $knownState = $this->statesByTenantId[$tenantId] ?? null;
        if ($knownState !== null && $now - $knownState->readAt < self::MIRROR_SECONDS) {
            return $knownState;
        }
        $mirroredState = $this->findMirroredState($tenantId);
        if ($mirroredState !== null && $now - $mirroredState->readAt < self::MIRROR_SECONDS) {
            return $this->statesByTenantId[$tenantId] = $mirroredState;
        }
        $driveControlStoreService = $this->getDriveControlStoreService();
        $driveTenantBreakerState = null;
        $unreadReason = 'a read of the control store failed moments ago and is not tried again yet';
        // a read that failed a moment ago (this or another worker of the pool) is not tried again, and after it one
        // caller asks while the others wait for nothing: the answer comes from what is known now, never after another
        // statement timeout
        if ($driveControlStoreService->beginStoreRead()) {
            try {
                $driveTenantBreakerState = $driveControlStoreService->findTenantBreakerState($tenantId);
                $driveControlStoreService->noteStoreReadSucceeded();
            } catch (Throwable $throwable) {
                $driveControlStoreService->rememberReadFailure();
                $unreadReason = static::describeReadFailure($throwable);
            }
        }
        if ($driveTenantBreakerState === null) {
            $lastReadState = $knownState;
            if ($mirroredState !== null && ($lastReadState === null || $mirroredState->readAt > $lastReadState->readAt)) {
                $lastReadState = $mirroredState;
            }
            if ($lastReadState !== null && $now - $lastReadState->readAt <= $this->getStaleServingSeconds()) {
                return $lastReadState;
            }
            return DriveTenantBreakerState::createUnread($tenantId, $now, $unreadReason);
        }
        $this->rememberState($driveTenantBreakerState);
        return $driveTenantBreakerState;
    }

    /**
     * A read failure for an operator's line: the error's short class name and its message without host names, IP
     * addresses, quoted values and credentials (`host=`, `user=`, `password=`, `dbname=`), at most 300 characters
     */
    public static function describeReadFailure(Throwable $throwable): string
    {
        $message = preg_replace('/\s+/', ' ', trim($throwable->getMessage())) ?? '';
        $message = preg_replace('/\b(host|hostaddr|user|password|dbname|port)\s*=\s*\S+/i', '$1=…', $message) ?? '';
        $message = preg_replace('/"[^"]*"|\'[^\']*\'/', '"…"', $message) ?? '';
        $message = preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?\b/', '…', $message) ?? '';
        $message = preg_replace('/\[?[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}\]?/i', '…', $message) ?? '';
        $message = preg_replace('/\b[a-z0-9-]+(?:\.[a-z0-9-]+)+\.[a-z]{2,}\b/i', '…', $message) ?? '';
        $shortClassName = substr((string)strrchr('\\' . $throwable::class, '\\'), 1);
        return mb_substr($shortClassName . ($message !== '' ? ': ' . $message : ''), 0, 300);
    }

    /** Counts a failure of the tenant's own resources; the threshold opens the breaker */
    public function recordFailure(DriveTenant $driveTenant): void
    {
        try {
            $this->rememberState($this->getDriveControlStoreService()->recordTenantBreakerFailure(
                $driveTenant->id,
                self::FAILURE_THRESHOLD,
                self::FAILURE_WINDOW_SECONDS,
                self::FIRST_PROBE_SECONDS,
                self::MAX_PROBE_SECONDS
            ));
        } catch (Throwable $throwable) {
            // the store cannot count it now: the call already failed for its caller; the prober's probes count on
            $this->logBookkeepingFailure('a failure of tenant ' . $driveTenant->id . ' was not counted', $throwable);
        }
    }


    /**
     * The prober's half-open probe of an open breaker (plan 3.3.1b, 3.3.5d): a success closes it, a failure backs off.
     * A closed breaker is never opened by a probe (only the tenant's own calls, fetches and acks count) and keeps the
     * failures they counted. A success that did not prove the database takes writes keeps the backoff
     * ({@see DriveControlStoreService::recordTenantBreakerProbe()}).
     */
    public function recordProbe(DriveTenant $driveTenant, bool $isSuccessful, bool $isWriteProven = true): DriveTenantBreakerState
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $currentState = $this->findState($driveTenant->id);
        if (!$currentState->isOpen) {
            return $currentState;
        }
        $driveTenantBreakerState = $driveControlStoreService->recordTenantBreakerProbe($driveTenant->id, $isSuccessful, self::FIRST_PROBE_SECONDS, self::MAX_PROBE_SECONDS, $isWriteProven);
        $this->rememberState($driveTenantBreakerState);
        return $driveTenantBreakerState;
    }

    /**
     * @return string[] the tenants whose breaker is open (one read of the store)
     * @throws Throwable when the store cannot be read: the caller admits nothing (never every tenant as closed)
     */
    public function findOpenTenantIds(): array
    {
        return $this->getDriveControlStoreService()->findOpenBreakerTenantIds();
    }

    /** Forgets the in-process mirror (the next read asks the cache or the store) */
    public function forgetMirroredStates(): void
    {
        $this->statesByTenantId = [];
    }

    /** The stale-serving bound ({@see STALE_SERVING_SETTING}); never negative */
    public function getStaleServingSeconds(): int
    {
        try {
            $staleServingSeconds = DriveServerSettings::get(self::STALE_SERVING_SETTING);
        } catch (Throwable) {
            $staleServingSeconds = null;
        }
        return max(0, is_int($staleServingSeconds) ? $staleServingSeconds : self::DEFAULT_STALE_SERVING_SECONDS);
    }

    public static function buildMirrorKey(string $tenantId): string
    {
        return self::KEY_PREFIX . $tenantId;
    }

    protected function rememberState(DriveTenantBreakerState $driveTenantBreakerState): void
    {
        $this->statesByTenantId[$driveTenantBreakerState->tenantId] = $driveTenantBreakerState;
        if (PHP_SAPI === 'cli') {
            return;
        }
        try {
            // kept for the stale-serving bound: trusted for MIRROR_SECONDS, served beyond only while the store is unreadable
            Cache::instance()->set(static::buildMirrorKey($driveTenantBreakerState->tenantId), $driveTenantBreakerState, max(self::MIRROR_SECONDS, $this->getStaleServingSeconds()));
        } catch (Throwable) {
        }
    }

    protected function findMirroredState(string $tenantId): ?DriveTenantBreakerState
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }
        try {
            $mirroredState = Cache::instance()->get(static::buildMirrorKey($tenantId));
        } catch (Throwable) {
            return null;
        }
        return $mirroredState instanceof DriveTenantBreakerState ? $mirroredState : null;
    }

    protected function logBookkeepingFailure(string $what, Throwable $throwable): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($throwable, LogLevel::WARNING, ['step' => 'tenant breaker: ' . $what], false);
        } catch (Throwable) {
            error_log('tenant breaker: ' . $what . ' (' . $throwable::class . ')');
        }
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }
}

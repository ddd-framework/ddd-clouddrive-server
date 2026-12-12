<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use Throwable;

/**
 * The breaker of a tenant (docs/operations.md › Tenants › Breaker, plan §3.3.1b): {@see FAILURE_THRESHOLD} failures of
 * its own resources (database not reachable, secrets that do not match, an enter that fails) within
 * {@see FAILURE_WINDOW_SECONDS} open it. While it is open the tenant's calls end 503 `TENANT_UNAVAILABLE` without
 * connecting and its jobs are not taken. It closes only by a successful half-open probe of the prober loop
 * (`app:drive:tenants:probe`, a subprocess per tenant with a hard deadline), never by a call or a consumer: the first
 * probe after {@see FIRST_PROBE_SECONDS}, then doubled per failed probe up to {@see MAX_PROBE_SECONDS}.
 *
 * The control store holds the state (authoritative for every pod). A web pod mirrors it in its cache for
 * {@see MIRROR_SECONDS}; a lost mirror is read again from the store, so cache loss never closes a breaker. Keys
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

    /** @var DriveTenantBreakerState[] the last state read per tenant id (in-process mirror) */
    protected array $statesByTenantId = [];

    public function isOpen(DriveTenant $driveTenant): bool
    {
        return $this->findState($driveTenant->id)->isOpen;
    }

    /**
     * The state of a tenant's breaker: the in-process or cache mirror while fresh, else the control store. A store
     * that cannot be read keeps the last state this process knew (closed when it knew none: the first enter of a
     * tenant needs the store anyway and fails closed there).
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
        try {
            $driveTenantBreakerState = $this->getDriveControlStoreService()->findTenantBreakerState($tenantId);
        } catch (Throwable) {
            return $knownState ?? $mirroredState ?? DriveTenantBreakerState::createClosed($tenantId, $now);
        }
        $this->rememberState($driveTenantBreakerState);
        return $driveTenantBreakerState;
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
        } catch (Throwable) {
            // the store cannot count it now: the call already failed for its caller; the prober's probes count on
        }
    }

    /** The prober's half-open (or routine) probe of a tenant: a success closes the breaker, a failure backs off */
    public function recordProbe(DriveTenant $driveTenant, bool $isSuccessful): DriveTenantBreakerState
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $currentState = $this->findState($driveTenant->id);
        if ($isSuccessful && !$currentState->isOpen) {
            // a closed breaker stays as it is: a routine probe does not clear the failures calls counted
            return $currentState;
        }
        $driveTenantBreakerState = $isSuccessful || $currentState->isOpen
            ? $driveControlStoreService->recordTenantBreakerProbe($driveTenant->id, $isSuccessful, self::FIRST_PROBE_SECONDS, self::MAX_PROBE_SECONDS)
            : $driveControlStoreService->recordTenantBreakerFailure($driveTenant->id, self::FAILURE_THRESHOLD, self::FAILURE_WINDOW_SECONDS, self::FIRST_PROBE_SECONDS, self::MAX_PROBE_SECONDS);
        $this->rememberState($driveTenantBreakerState);
        return $driveTenantBreakerState;
    }

    /** @return string[] the tenants whose breaker is open (one read of the store; the in-process mirror on failure) */
    public function findOpenTenantIds(): array
    {
        try {
            return $this->getDriveControlStoreService()->findOpenBreakerTenantIds();
        } catch (Throwable) {
            return array_values(array_map('strval', array_keys(array_filter($this->statesByTenantId, static fn (DriveTenantBreakerState $state): bool => $state->isOpen))));
        }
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
            Cache::instance()->set(static::buildMirrorKey($driveTenantBreakerState->tenantId), $driveTenantBreakerState, self::MIRROR_SECONDS);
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

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }
}

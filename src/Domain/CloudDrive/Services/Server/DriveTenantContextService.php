<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantDatabaseConnectionProvider;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Symfony\Messenger\WorkerStateReset;

/**
 * The tenant a request, a job or a command runs for (docs/operations.md › Tenants). Without the tenant file the
 * service is single-tenant: no tenant is ever active, every resource is the one of the environment, every key is
 * the one of 2.x.
 *
 * **Entering** a tenant (multi-tenant mode, at most one at a time, no nesting):
 * 1. a transaction left open on the active scope is an isolation failure (the leave checks of the consumer run before
 *    the ack; here they are repeated as a safety net);
 * 2. Core's active scope `T_<ID>` with the tenant generation, its connection values from the tenant's verified secret
 *    files ({@see DriveTenantDatabaseConnectionProvider});
 * 3. in a long-lived process that served another tenant (or generation) before: Core's fail-closed reset
 *    ({@see WorkerStateReset::resetForScopeChange()}: connections, registries, rights switch, every worker state
 *    resetter of the drive), any failure ends the switch;
 * 4. the issues context `tenant`.
 * Any exception there is an isolation failure: the caller must not work for the tenant (a request answers 500, a
 * consumer exits 70).
 *
 * Every cache and lock key of the drive goes through {@see buildCacheKey()}, every temp file of a tenant's bytes below
 * {@see getTemporaryDirectory()}.
 */
class DriveTenantContextService extends Service
{
    public const string ISSUES_CONTEXT_TENANT = 'tenant';

    public const string TEMPORARY_DIRECTORY_NAME = 'drive';

    protected ?DriveTenant $activeTenant = null;

    /** @var string|null `<tenant id>@<generation>` the process state last belonged to (a long-lived process) */
    protected ?string $lastEnteredTenantKey = null;

    public function __construct(protected ?WorkerStateReset $workerStateReset = null)
    {
    }

    public static function instance(): static
    {
        /** @var static $driveTenantContextService */
        $driveTenantContextService = DDDService::instance()->getService(static::class);
        return $driveTenantContextService;
    }

    public function isMultiTenantMode(): bool
    {
        return DriveTenantRegistryLoader::isMultiTenantMode();
    }

    public function getRegistry(): DriveTenantRegistry
    {
        return DriveTenantRegistryLoader::getCurrentRegistry();
    }

    public function getActiveTenant(): ?DriveTenant
    {
        return $this->activeTenant;
    }

    /** The active tenant; in multi-tenant mode without one an isolation failure (fail closed, I6) */
    public function requireActiveTenant(): DriveTenant
    {
        if ($this->activeTenant === null) {
            throw DriveTenantIsolationException::withMessage('No tenant is active: the drive serves nothing outside a tenant in multi-tenant mode.');
        }
        return $this->activeTenant;
    }

    /** The tenant id of the control store and the logs: the active one, `default` single-tenant */
    public function getActiveTenantIdOrDefault(): string
    {
        if (!$this->isMultiTenantMode()) {
            return DriveTenant::RESERVED_IDS[0];
        }
        return $this->requireActiveTenant()->id;
    }

    /**
     * Enters a tenant (class docblock). Entering the tenant that is active already (same generation) does nothing.
     *
     * @throws DriveTenantIsolationException another tenant is active, or a transaction is open
     * @throws \Throwable Core's fail-closed reset failed (an isolation failure)
     */
    public function enterTenant(DriveTenant $driveTenant): void
    {
        if ($this->activeTenant !== null) {
            if ($this->activeTenant->id === $driveTenant->id && $this->activeTenant->generation === $driveTenant->generation) {
                return;
            }
            throw DriveTenantIsolationException::withMessage('A tenant is entered while another one is active.');
        }
        $this->assertNoOpenTransaction();
        if (EntityManagerFactory::getScopeConnectionProvider() === null) {
            EntityManagerFactory::setScopeConnectionProvider(new DriveTenantDatabaseConnectionProvider());
        }
        EntityManagerFactory::setActiveScope($driveTenant->getScope(), $driveTenant->generation);
        $tenantKey = $driveTenant->id . '@' . $driveTenant->generation;
        try {
            if ($this->lastEnteredTenantKey !== null && $this->lastEnteredTenantKey !== $tenantKey) {
                // a long-lived process (consumer, command loop) served another tenant or generation before: fail closed
                $this->workerStateReset?->resetForScopeChange();
            }
        } catch (\Throwable $throwable) {
            EntityManagerFactory::setActiveScope(null);
            throw $throwable;
        }
        $this->lastEnteredTenantKey = $tenantKey;
        $this->activeTenant = $driveTenant;
        $this->getIssuesLogService()?->setContextValue(self::ISSUES_CONTEXT_TENANT, $driveTenant->id);
    }

    /**
     * Leaves the active tenant (nothing when none is active).
     *
     * @throws DriveTenantIsolationException a transaction is still open on the tenant's connection
     */
    public function leaveTenant(): void
    {
        if ($this->activeTenant === null) {
            return;
        }
        $this->assertNoOpenTransaction();
        $this->activeTenant = null;
        $this->getIssuesLogService()?->setContextValue(self::ISSUES_CONTEXT_TENANT, null);
        EntityManagerFactory::setActiveScope(null);
    }

    /**
     * A drive cache or lock key: single-tenant unchanged; multi-tenant with the tenant id and its database identity
     * (`clouddrive.t.<tenant>.<dbIdentity>.<rest>`), so no key of one tenant equals a key of another (I5), and a key of
     * an earlier database of the same tenant is never read against a new one.
     */
    public function buildCacheKey(string $key): string
    {
        if (!$this->isMultiTenantMode()) {
            return $key;
        }
        $driveTenant = $this->requireActiveTenant();
        $rest = str_starts_with($key, 'clouddrive.') ? substr($key, strlen('clouddrive.')) : $key;
        return 'clouddrive.t.' . $driveTenant->id . '.' . $driveTenant->getDatabaseIdentity() . '.' . $rest;
    }

    /**
     * The directory of temp files of the active tenant's bytes: single-tenant the system's temp directory; multi-tenant
     * `<temp>/drive/<tenant>/` (0700), created on demand, and in a web process one directory per FPM child below it.
     */
    public function getTemporaryDirectory(): string
    {
        if (!$this->isMultiTenantMode()) {
            return sys_get_temp_dir();
        }
        $temporaryDirectory = rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMPORARY_DIRECTORY_NAME . '/' . $this->requireActiveTenant()->id;
        if (PHP_SAPI !== 'cli') {
            $temporaryDirectory .= '/' . getmypid();
        }
        if (!is_dir($temporaryDirectory) && !@mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
            throw DriveTenantIsolationException::withMessage('The temp directory of the tenant cannot be created.');
        }
        return $temporaryDirectory;
    }

    /** A tenant-scoped temp file (`tempnam` in {@see getTemporaryDirectory()}) */
    public function createTemporaryFile(string $prefix): string|false
    {
        return tempnam($this->getTemporaryDirectory(), $prefix);
    }

    protected function assertNoOpenTransaction(): void
    {
        $activeScopeKey = EntityManagerFactory::getActiveScopeKey();
        if ($activeScopeKey === null) {
            return;
        }
        $entityManager = EntityManagerFactory::getExistingInstanceForCleanup($activeScopeKey);
        if ($entityManager !== null && $entityManager->getConnection()->isTransactionActive()) {
            throw DriveTenantIsolationException::withMessage('A transaction of the active tenant is still open.');
        }
    }

    protected function getIssuesLogService(): ?IssuesLogService
    {
        /** @var IssuesLogService|null $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        return $issuesLogService;
    }
}

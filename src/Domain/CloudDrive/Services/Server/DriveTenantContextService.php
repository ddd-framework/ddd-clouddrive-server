<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DDD\Infrastructure\Cache\Cache;
use Psr\Log\LogLevel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantDatabaseConnectionProvider;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantSecretFiles;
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
 * Every tenant cache and lock key of the drive carries {@see buildCacheKey()} (through
 * {@see DriveMaintenanceService::buildScopeKeyPart()}); platform keys (`clouddrive.platform.…`: breaker, verified
 * database identities, rates) carry the tenant id where they are about one. Every temp file of a tenant's bytes is
 * below {@see getTemporaryDirectory()}.
 */
class DriveTenantContextService extends Service
{
    /** Seconds to connect to a tenant's direct host for its identity check */
    public const int DIRECT_HOST_CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * The statement timeout of the enter's statements on a tenant's database (its identity, its roles, its direct host):
     * under the consumers' fetch deadline, so a database silent after the handshake is the tenant's failure, counted
     */
    public const int TENANT_STATEMENT_TIMEOUT_MILLISECONDS = 3000;

    public const string DATABASE_IDENTITY_MEMO_KEY_PREFIX = 'clouddrive.platform.dbidentity.';

    public const int DATABASE_IDENTITY_MEMO_SECONDS = 300;

    public const string ISSUES_CONTEXT_TENANT = 'tenant';

    public const string TEMPORARY_DIRECTORY_NAME = 'drive';

    protected ?DriveTenant $activeTenant = null;

    /** {@see setControlStoreTimeReporter()} */
    protected ?Closure $controlStoreTimeReporter = null;

    /** The side last reported to {@see $controlStoreTimeReporter} (true: the store's) */
    protected bool $isControlStoreTimeReported = false;

    /** @var string|null `<tenant id>@<generation>` the process state last belonged to (a long-lived process) */
    protected ?string $lastEnteredTenantKey = null;

    /** The secret files of the active tenant's generation, read and verified once per entry (memory only, never a cache) */
    protected ?DriveTenantSecretFiles $activeTenantSecretFiles = null;

    /** The registry generation whose binding mismatches were alerted (or found without one to alert) */
    protected ?string $bindingMismatchAlertedGeneration = null;

    /** The database scope key of the tenant entered last (checked for an open transaction at the next enter) */
    protected ?string $lastEnteredScopeKey = null;

    /** @var string[] `<tenant>@<generation>` whose database identity this process verified */
    protected array $verifiedDatabaseIdentityTenantKeys = [];

    /** @var string|null Why this process cannot run multi-tenant ('' = fine), checked once per registry generation */
    protected ?string $multiTenantConfigurationError = null;

    protected ?string $multiTenantConfigurationCheckedGeneration = null;

    public const array REFUSED_ENVIRONMENT_VARIABLES = [
        'PLATFORM_DB_DEFAULT_HOST', 'PLATFORM_DB_DEFAULT_DATABASE', 'PLATFORM_DB_DEFAULT_USER', 'PLATFORM_DB_DEFAULT_PASSWORD',
        'PLATFORM_DB_DEFAULT_DIRECT_HOST', 'PLATFORM_DB_DEFAULT_DIRECT_USER', 'PLATFORM_DB_DEFAULT_DIRECT_PASSWORD',
        'CLOUDDRIVE_SERVER_API_KEYS', 'CLOUDDRIVE_CONTEXT_PUBLIC_KEYS', 'CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS',
    ];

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
        $driveTenantRegistry = DriveTenantRegistryLoader::getCurrentRegistry();
        if ($driveTenantRegistry->generation !== $this->bindingMismatchAlertedGeneration) {
            $this->bindingMismatchAlertedGeneration = $driveTenantRegistry->generation;
            $this->alertLongBindingMismatches($driveTenantRegistry);
        }
        return $driveTenantRegistry;
    }

    /**
     * §2.3.4: a tenant that serves its previous generation because its secrets do not match its entry alerts once
     * per registry generation after {@see DriveTenantRegistryLoader::BINDING_MISMATCH_ALERT_SECONDS} (platform log,
     * no tenant answer).
     */
    protected function alertLongBindingMismatches(DriveTenantRegistry $driveTenantRegistry): void
    {
        $tenantIds = $driveTenantRegistry->findTenantIdsWithBindingMismatchOlderThan(DriveTenantRegistryLoader::BINDING_MISMATCH_ALERT_SECONDS, time());
        if ($tenantIds === []) {
            // re-check at the next registry read while a mismatch is younger than the alert time
            $this->bindingMismatchAlertedGeneration = $driveTenantRegistry->findTenantIdsWithBindingMismatchOlderThan(0, time()) === [] ? $driveTenantRegistry->generation : null;
            return;
        }
        $this->getIssuesLogService()?->logThrowable(
            DriveTenantIsolationException::withMessage('SECRET_BINDING_MISMATCH: tenants serve their previous generation, their secrets do not match their entry: ' . implode(', ', $tenantIds)),
            LogLevel::ERROR
        );
    }

    public function getActiveTenant(): ?DriveTenant
    {
        return $this->activeTenant;
    }

    /** Multi-tenant: the active tenant (an isolation failure without one); single-tenant: null */
    public function getActiveTenantIfMultiTenant(): ?DriveTenant
    {
        return $this->isMultiTenantMode() ? $this->requireActiveTenant() : null;
    }

    /**
     * A secret file of the active tenant (`db/…`, `storage/…`, `queue/signingKey`), from the bytes its generation was
     * computed from (I18); an isolation failure without an active tenant.
     *
     * @throws DriveTenantUnavailableException the files changed since the generation was computed
     */
    public function findTenantSecretValue(string $fileName): ?string
    {
        $driveTenant = $this->requireActiveTenant();
        $this->activeTenantSecretFiles ??= DriveTenantSecretFiles::readVerified($driveTenant->secretDirectory, $driveTenant->getSecretDigests());
        return $this->activeTenantSecretFiles->findValue($fileName);
    }

    /** A secret file of the platform's own directory (fingerprint key, token signing keys); null when missing */
    public function findPlatformSecretValue(string $fileName): ?string
    {
        return DriveTenantSecretFiles::readDirectory($this->getRegistry()->platform->platformSecretsDirectory, [$fileName])->findValue($fileName);
    }

    /**
     * Why this process cannot serve tenants; null when it can (checked once per registry generation, docs/operations.md › Tenants
     * › Start checks): the tenant file loaded, `Base.Database.requireActiveScope` on, the worker monitoring off, no
     * single-tenant database, credential, context key or token secret in the environment.
     */
    public function findMultiTenantConfigurationError(): ?string
    {
        // the registry generation and the scope requirement (a setting tests change at runtime)
        $registryGeneration = $this->getRegistry()->generation . '|' . (EntityManagerFactory::isActiveScopeRequired() ? '1' : '0');
        if ($this->multiTenantConfigurationError !== null && $this->multiTenantConfigurationCheckedGeneration === $registryGeneration) {
            return $this->multiTenantConfigurationError === '' ? null : $this->multiTenantConfigurationError;
        }
        $this->multiTenantConfigurationCheckedGeneration = $registryGeneration;
        $errors = [];
        $loadError = $this->getRegistry()->loadError;
        if ($loadError !== null) {
            $errors[] = $loadError;
        }
        if (!EntityManagerFactory::isActiveScopeRequired()) {
            $errors[] = 'Base.Database.requireActiveScope is off';
        }
        if (Config::getSetting('Common.Workers.enabled') === true) {
            $errors[] = 'the worker monitoring (Common.Workers.enabled) is on';
        }
        foreach (self::REFUSED_ENVIRONMENT_VARIABLES as $variableName) {
            if ((string)(getenv($variableName) ?: ($_ENV[$variableName] ?? '')) !== '') {
                $errors[] = $variableName . ' is set';
            }
        }
        $this->multiTenantConfigurationError = implode('; ', $errors);
        return $errors === [] ? null : $this->multiTenantConfigurationError;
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
        $configurationError = $this->findMultiTenantConfigurationError();
        if ($configurationError !== null) {
            throw DriveTenantIsolationException::withMessage('This process cannot serve tenants: ' . $configurationError . '.');
        }
        // nothing of the previous tenant may still be open: its transaction, its work waiting for a commit
        $this->assertNoOpenTransaction($this->lastEnteredScopeKey);
        $this->assertNoPendingAfterCommitWork();
        if (EntityManagerFactory::getScopeConnectionProvider() === null) {
            EntityManagerFactory::setScopeConnectionProvider(new DriveTenantDatabaseConnectionProvider());
        }
        EntityManagerFactory::setActiveScope($driveTenant->getScope(), $driveTenant->generation);
        $tenantKey = $driveTenant->id . '@' . $driveTenant->generation;
        try {
            if ($this->lastEnteredTenantKey !== null && $this->lastEnteredTenantKey !== $tenantKey) {
                // a long-lived process (consumer, command loop) served another tenant or generation before: fail closed
                if ($this->workerStateReset === null) {
                    throw DriveTenantIsolationException::withMessage('Another tenant is entered, but no worker state reset is available.');
                }
                $this->workerStateReset->resetForScopeChange();
            }
        } catch (\Throwable $throwable) {
            EntityManagerFactory::setActiveScope(null);
            throw $throwable;
        }
        $this->lastEnteredTenantKey = $tenantKey;
        $this->lastEnteredScopeKey = EntityManagerFactory::getActiveScopeKey();
        $this->activeTenant = $driveTenant;
        $this->activeTenantSecretFiles = null;
        $this->getIssuesLogService()?->setContextValue(self::ISSUES_CONTEXT_TENANT, $driveTenant->id);
        if (in_array($tenantKey, $this->verifiedDatabaseIdentityTenantKeys, true)) {
            return;
        }
        $verifiedAt = $this->findDatabaseIdentityVerifiedAtInPool($tenantKey);
        if ($verifiedAt !== null && time() - $verifiedAt < self::DATABASE_IDENTITY_MEMO_SECONDS) {
            return;
        }
        try {
            $this->assertDatabaseIdentityOfActiveTenant();
        } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
            if ($driveTenantUnavailableException->isPlatformCause && $verifiedAt !== null && time() - $verifiedAt < self::DATABASE_IDENTITY_MEMO_SECONDS + $this->getStaleServingSeconds()) {
                // the control store cannot confirm it now: an identity verified before is served on, like the
                // breaker's last state, up to the stale-serving bound (a store outage costs no tenant)
                return;
            }
            $this->abandonTenant();
            throw $driveTenantUnavailableException;
        } catch (\Throwable $throwable) {
            $this->abandonTenant();
            throw $throwable;
        }
        $this->verifiedDatabaseIdentityTenantKeys[] = $tenantKey;
        $this->markDatabaseIdentityVerifiedInPool($tenantKey);
    }

    /**
     * Who is told when the enter spends time on the control store (`true`) and back on the tenant's database (`false`):
     * the consumer's transport reports it to the supervisor, so the enter's questions to the store (the identity claim,
     * the trust check's store part) are the platform's time and its statements on the tenant's database (rollbacks
     * included) the tenant's
     */
    public function setControlStoreTimeReporter(?Closure $controlStoreTimeReporter): void
    {
        $this->controlStoreTimeReporter = $controlStoreTimeReporter;
        $this->isControlStoreTimeReported = false;
    }

    protected function reportControlStoreTime(bool $isControlStoreTime): void
    {
        $this->isControlStoreTimeReported = $isControlStoreTime;
        if ($this->controlStoreTimeReporter !== null) {
            ($this->controlStoreTimeReporter)($isControlStoreTime);
        }
    }

    /** The question for the server identity of the active tenant's database (`system_identifier`, `database_oid`) */
    protected function buildDatabaseIdentityQuery(): string
    {
        return 'SELECT (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) AS system_identifier,
                       (SELECT oid::bigint FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()) AS database_oid';
    }

    /**
     * Runs statements on the active tenant's connection inside a transaction of their own with
     * {@see TENANT_STATEMENT_TIMEOUT_MILLISECONDS} (`SET LOCAL`: it holds on a pooled connection in transaction mode and
     * ends with the transaction), rolled back after (they only read)
     *
     * @throws DriveTenantUnavailableException the tenant's connection failed before the work (its cause)
     * @throws \Throwable the work's failure, or a statement past the timeout
     */
    protected function runBoundedOnTenantConnection(Closure $work): mixed
    {
        $tenantConnection = EntityManagerFactory::getInstance()->getConnection();
        try {
            $tenantConnection->beginTransaction();
            $tenantConnection->executeStatement('SET LOCAL statement_timeout = ' . self::TENANT_STATEMENT_TIMEOUT_MILLISECONDS);
        } catch (\Throwable) {
            // the tenant's own connection failed: its cause, never a failure of the store
            if ($tenantConnection->isTransactionActive()) {
                try {
                    $tenantConnection->rollBack();
                } catch (\Throwable) {
                }
            }
            throw DriveTenantUnavailableException::forCaller();
        }
        try {
            return $work($tenantConnection);
        } finally {
            if ($tenantConnection->isTransactionActive()) {
                // the rollback waits on the tenant's database: its time, whichever side the work ended on; then
                // back to that side (a store failure's bookkeeping stays the platform's)
                $wasControlStoreTime = $this->isControlStoreTimeReported;
                if ($wasControlStoreTime) {
                    $this->reportControlStoreTime(false);
                }
                $this->rollBackTenantConnectionQuietly($tenantConnection);
                if ($wasControlStoreTime) {
                    $this->reportControlStoreTime(true);
                }
            }
        }
    }

    /** Rolls back the bounded transaction on the tenant's connection (it only read); a failure is left to the next use */
    protected function rollBackTenantConnectionQuietly(Connection $tenantConnection): void
    {
        try {
            $tenantConnection->rollBack();
        } catch (\Throwable) {
        }
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }

    /** `settings.tenants.breakerStaleServingSeconds`: how long a verified identity outlives its memo while the store cannot answer */
    protected function getStaleServingSeconds(): int
    {
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        return $driveTenantBreakerService->getStaleServingSeconds();
    }

    /**
     * Web workers forget their process state after every request: when a tenant generation's identity was verified is
     * kept in the pool's cache (platform state; a new generation is checked again). It is trusted for
     * {@see DATABASE_IDENTITY_MEMO_SECONDS}, then verified again; while the control store cannot answer, it is served
     * on up to the breaker's stale-serving bound. Without a shared cache each request verifies again (a control-store
     * outage is then a 503 at once). Null: never verified (or the cache lost it).
     */
    protected function findDatabaseIdentityVerifiedAtInPool(string $tenantKey): ?int
    {
        if (PHP_SAPI === 'cli' && !$this->isPoolMemoUsedInCli()) {
            return null;
        }
        try {
            $verifiedAt = Cache::instance()->get(static::buildDatabaseIdentityMemoKey($tenantKey));
        } catch (\Throwable) {
            return null;
        }
        return is_int($verifiedAt) ? $verifiedAt : null;
    }

    /**
     * The cache key of a tenant generation's identity memo (`<id>@<generation>` written with a dot: `@` is reserved
     * in cache keys, and a key with it was never stored)
     */
    public static function buildDatabaseIdentityMemoKey(string $tenantKey): string
    {
        return self::DATABASE_IDENTITY_MEMO_KEY_PREFIX . str_replace('@', '.', $tenantKey);
    }

    /** CLI processes keep the verification in process; a test of the web path turns the pool memo on */
    protected function isPoolMemoUsedInCli(): bool
    {
        return false;
    }

    protected function markDatabaseIdentityVerifiedInPool(string $tenantKey): void
    {
        if (PHP_SAPI === 'cli' && !$this->isPoolMemoUsedInCli()) {
            return;
        }
        try {
            Cache::instance()->set(static::buildDatabaseIdentityMemoKey($tenantKey), time(), self::DATABASE_IDENTITY_MEMO_SECONDS + $this->getStaleServingSeconds());
        } catch (\Throwable) {
        }
    }

    /**
     * The first time a process enters a tenant generation: the database its connection reaches is identified by the
     * server (`system_identifier` of the cluster, the database OID), not by configured names, and must be held by
     * this tenant alone in the control store (§2.3; an alias host name, a pooler or a copied secret that reaches
     * another tenant's database is refused). A refusal or an unknown identity: 503 `TENANT_UNAVAILABLE` for the
     * caller, the reason in the issues log.
     *
     * @throws DriveTenantUnavailableException
     */
    /**
     * The tenant's database roles reach no write on the control store (§3.3.16): checked with the tenant's own
     * connection when it is first entered (per generation, with its database identity). A violation or a check that
     * cannot be made: the tenant is not served (503, the reason in the platform log), the other tenants are.
     *
     * @throws DriveTenantUnavailableException
     */
    protected function assertTrustBoundaryOfActiveTenant(DriveControlStoreService $driveControlStoreService): void
    {
        $driveTenant = $this->requireActiveTenant();
        try {
            // the tenant's secret files: its cause
            $loginRoleName = (string)(DriveTenantSecretFiles::readVerified($driveTenant->secretDirectory, $driveTenant->getSecretDigests())->findValue('db/user') ?? '');
        } catch (\Throwable) {
            throw DriveTenantUnavailableException::forCaller();
        }
        try {
            // the tenant's statements in it run bounded on its connection; the store's under the store's timeout, each
            // reported as the side it waits on (a stall of the store is never the tenant's)
            $trustBoundaryViolation = $this->runBoundedOnTenantConnection(fn(Connection $tenantConnection) => $driveControlStoreService->findTenantTrustBoundaryViolation(
                $driveTenant->id,
                $tenantConnection,
                $loginRoleName,
                fn(bool $isControlStoreTime) => $this->reportControlStoreTime($isControlStoreTime)
            ));
            $this->reportControlStoreTime(false);
        } catch (\Throwable $throwable) {
            // the time stays with the side that failed: the tenant's connection was asked as the tenant's time, the
            // store as the platform's (what follows for a store failure is the store's too)
            $isTenantCause = $throwable instanceof DriveControlStoreUnavailableException && $throwable->isApplicationConnectionFailure
                || $throwable instanceof DriveTenantUnavailableException && !$throwable->isPlatformCause;
            $this->getIssuesLogService()?->logThrowable(
                DriveTenantIsolationException::withMessage(sprintf('CONTROL_STORE_TRUST_BOUNDARY: tenant %s cannot be verified now: %s', $driveTenant->id, $throwable->getMessage())),
                LogLevel::WARNING
            );
            if ($isTenantCause) {
                // the tenant's own connection could not be asked: its cause, counted for its breaker
                throw DriveTenantUnavailableException::forCaller();
            }
            // the store failed, no violation was found: the platform's cause, served stale like the identity claim,
            // never the tenant's breaker; remembered like any failed read of the store
            $driveControlStoreService->rememberReadFailure();
            throw DriveTenantUnavailableException::forPlatformCause();
        }
        if ($trustBoundaryViolation === null) {
            return;
        }
        $this->getIssuesLogService()?->logThrowable(
            DriveTenantIsolationException::withMessage(sprintf('CONTROL_STORE_TRUST_BOUNDARY: tenant %s is not served: %s', $driveTenant->id, $trustBoundaryViolation)),
            LogLevel::ERROR
        );
        throw DriveTenantUnavailableException::forCaller();
    }

    /**
     * The direct host (`db/directHost`, `db/directPort`: schema applies and named locks connect there, past the pooler)
     * must reach the database the pooled connection reached: the same server identity, asked on a short connection of
     * its own. Another database, or one that cannot be asked: the tenant is not served (503, the reason in the
     * platform log), so a lock or a schema change never lands in another tenant's database.
     *
     * @throws DriveTenantUnavailableException
     */
    protected function assertDirectHostReachesTheSameDatabase(string $pooledSystemIdentifier, int $pooledDatabaseOid): void
    {
        $driveTenant = $this->requireActiveTenant();
        try {
            $directIdentity = $this->findDirectHostDatabaseIdentity(DriveTenantSecretFiles::readVerified($driveTenant->secretDirectory, $driveTenant->getSecretDigests()));
            $isSameDatabase = $directIdentity !== null
                && hash_equals($pooledSystemIdentifier, (string)($directIdentity['system_identifier'] ?? ''))
                && (int)($directIdentity['database_oid'] ?? -1) === $pooledDatabaseOid;
            $mismatchDetail = $isSameDatabase ? null : 'reaches another database than its pooled connection';
        } catch (\Throwable $throwable) {
            $mismatchDetail = 'cannot be asked (' . $throwable::class . '), so it is not known to reach the same database';
        }
        if ($mismatchDetail === null) {
            return;
        }
        $this->getIssuesLogService()?->logThrowable(
            DriveTenantIsolationException::withMessage(sprintf('SECRET_BINDING_MISMATCH: the direct host of tenant %s %s; the tenant is not served.', $driveTenant->id, $mismatchDetail)),
            LogLevel::ERROR
        );
        throw DriveTenantUnavailableException::forCaller();
    }

    /**
     * The server identity of the database on the tenant's direct host (`system_identifier`, `database_oid`), on a
     * connection opened and closed for the question (5 s to connect); null when the answer has no identity
     *
     * @return array<string, mixed>|null
     */
    protected function findDirectHostDatabaseIdentity(DriveTenantSecretFiles $driveTenantSecretFiles): ?array
    {
        $directConnection = DriverManager::getConnection(EntityManagerFactory::getDialect()->connectionParams([
            'driver' => 'pdo_pgsql',
            'host' => (string)$driveTenantSecretFiles->findValue('db/directHost'),
            'port' => (int)$driveTenantSecretFiles->findValue('db/directPort'),
            'user' => (string)$driveTenantSecretFiles->findValue('db/user'),
            'password' => (string)$driveTenantSecretFiles->findValue('db/password'),
            'dbname' => (string)$driveTenantSecretFiles->findValue('db/database'),
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => self::DIRECT_HOST_CONNECT_TIMEOUT_SECONDS,
        ]));
        try {
            // a connection of its own, past the pooler: its session setting ends with it
            $directConnection->executeStatement('SET statement_timeout = ' . self::TENANT_STATEMENT_TIMEOUT_MILLISECONDS);
            $directIdentity = $directConnection->fetchAssociative(
                'SELECT (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) AS system_identifier,
                        (SELECT oid::bigint FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()) AS database_oid'
            );
        } finally {
            $directConnection->close();
        }
        return is_array($directIdentity) ? $directIdentity : null;
    }

    protected function assertDatabaseIdentityOfActiveTenant(): void
    {
        $driveTenant = $this->requireActiveTenant();
        try {
            // the tenant's database: its time, bounded by the statement timeout (a database silent after the handshake
            // fails here, counted for its breaker, instead of holding the caller until a kill)
            $databaseIdentityQuery = $this->buildDatabaseIdentityQuery();
            $databaseIdentity = $this->runBoundedOnTenantConnection(static fn(Connection $tenantConnection) => $tenantConnection->fetchAssociative($databaseIdentityQuery));
        } catch (\Throwable $throwable) {
            throw DriveTenantUnavailableException::forCaller();
        }
        if (!is_array($databaseIdentity) || ($databaseIdentity['system_identifier'] ?? '') === '' || ($databaseIdentity['database_oid'] ?? null) === null) {
            throw DriveTenantUnavailableException::forCaller();
        }
        $driveControlStoreService = $this->getDriveControlStoreService();
        if (!$driveControlStoreService->beginStoreRead()) {
            // the store failed a moment ago, or another caller asks it now: not asked (no wait for its timeout); the
            // platform's cause
            throw DriveTenantUnavailableException::forPlatformCause();
        }
        $this->reportControlStoreTime(true);
        try {
            $holderTenantId = $driveControlStoreService->claimTenantDatabaseIdentity((string)$databaseIdentity['system_identifier'], (int)$databaseIdentity['database_oid'], $driveTenant->id);
            $driveControlStoreService->noteStoreReadSucceeded();
        } catch (\Throwable $throwable) {
            // the control store cannot confirm the binding: fail closed, as the platform's cause (no tenant's breaker);
            // the time stays the platform's (what follows is the store's: remembering the failure, the close)
            $driveControlStoreService->rememberReadFailure();
            throw DriveTenantUnavailableException::forPlatformCause();
        }
        $this->reportControlStoreTime(false);
        if ($holderTenantId === $driveTenant->id) {
            $this->assertDirectHostReachesTheSameDatabase((string)$databaseIdentity['system_identifier'], (int)$databaseIdentity['database_oid']);
            $this->assertTrustBoundaryOfActiveTenant($driveControlStoreService);
            return;
        }
        if ($holderTenantId !== $driveTenant->id) {
            $this->getIssuesLogService()?->logThrowable(
                DriveTenantIsolationException::withMessage(sprintf(
                    'SECRET_BINDING_MISMATCH: the database of tenant %s is %s (server identity); the tenant is not served.',
                    $driveTenant->id,
                    str_ends_with($holderTenantId, DriveControlStoreService::TENANT_DATABASE_MOVED_SUFFIX) ? 'not the one it holds' : 'held by another tenant'
                )),
                LogLevel::ERROR
            );
            throw DriveTenantUnavailableException::forCaller();
        }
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
        $this->assertNoOpenTransaction(EntityManagerFactory::getActiveScopeKey());
        $this->assertNoPendingAfterCommitWork();
        $this->deleteOwnTemporaryDirectory();
        $this->activeTenant = null;
        $this->activeTenantSecretFiles = null;
        $this->getIssuesLogService()?->setContextValue(self::ISSUES_CONTEXT_TENANT, null);
        EntityManagerFactory::setActiveScope(null);
    }

    /**
     * Leaves the active tenant whatever its state: an open transaction is rolled back first (the end of a request or
     * job that failed half-way). Never throws.
     */
    public function abandonTenant(): void
    {
        if ($this->activeTenant === null) {
            return;
        }
        try {
            $activeScopeKey = EntityManagerFactory::getActiveScopeKey();
            $entityManager = $activeScopeKey === null ? null : EntityManagerFactory::getExistingInstanceForCleanup($activeScopeKey);
            $connection = $entityManager?->getConnection();
            while ($connection !== null && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            // the connection is gone: nothing is open on it
        }
        // rolled back: the work that waited for a commit is dropped with it (it never runs under another tenant)
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        $driveAfterCommitService->discardPending();
        $this->deleteOwnTemporaryDirectory();
        $this->activeTenant = null;
        $this->activeTenantSecretFiles = null;
        $this->getIssuesLogService()?->setContextValue(self::ISSUES_CONTEXT_TENANT, null);
        EntityManagerFactory::setActiveScope(null);
    }

    /**
     * Whether a tenant may be served now: its breaker is closed (docs/operations.md › Tenants › Breaker and prober). Its
     * secrets are verified when its resources are built.
     */
    public function isTenantServable(DriveTenant $driveTenant): bool
    {
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        return !$driveTenantBreakerService->isOpen($driveTenant);
    }

    /** A failure of the active tenant's own resources (its database, its secrets, its store): counted by its breaker */
    public function recordFailureOfActiveTenant(): void
    {
        if ($this->activeTenant === null) {
            return;
        }
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        $driveTenantBreakerService->recordFailure($this->activeTenant);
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
        $tenantTemporaryDirectory = $this->getTenantTemporaryDirectory($this->requireActiveTenant()->id);
        $temporaryDirectory = $tenantTemporaryDirectory . '/' . getmypid();
        if (!is_dir($temporaryDirectory)) {
            // a process that died (a killed FPM child, a consumer) left its directory: deleted before anything counts
            $this->deleteTemporaryDirectoriesOfDeadProcesses($tenantTemporaryDirectory);
            if (!@mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
                throw DriveTenantIsolationException::withMessage('The temp directory of the tenant cannot be created.');
            }
        }
        return $temporaryDirectory;
    }

    /** `<temp>/drive/<tenant>`: one subdirectory per process (`<pid>`), emptied when the process leaves the tenant */
    public function getTenantTemporaryDirectory(string $tenantId): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMPORARY_DIRECTORY_NAME . '/' . $tenantId;
    }

    /**
     * The room left for the active tenant's temp files in this pod (docs/operations.md › Tenants › Scratch): in web pods
     * `limits.webScratchBytes` minus what every process of the tenant holds in its directory now; null = no tenant
     * budget (single-tenant, a consumer pod: its own scratch volume is the bound).
     */
    public function findTenantScratchRoomBytes(): ?int
    {
        $driveTenant = $this->getActiveTenantIfMultiTenant();
        if ($driveTenant === null || !$this->isWebProcess() || $driveTenant->limits->webScratchBytes === null) {
            return null;
        }
        return max(0, $driveTenant->limits->webScratchBytes - static::measureDirectoryBytes($this->getTenantTemporaryDirectory($driveTenant->id)));
    }

    /**
     * Multi-tenant: reserves `$bytes` of the scratch for this process before it writes them, under a lock shared by
     * every process of the pod (`<temp>/drive/.reservations`, one file per process: `<bytes> <tenant>`). Every byte is
     * counted once: a process holds the larger of its reservation and what its temp directories hold now (bytes written
     * under a reservation are part of it, not added to it); this process adds its new reservation to what it holds.
     * Three checks, apart:
     * - the pod's configured room `$configuredLimitBytes` (`ingest.localScratchBytes`,
     *   {@see DriveBlobsService::findConfiguredScratchBytes()}; every tenant's processes count);
     * - the free space of the temp file system: only what is reserved and not written yet counts against it (the
     *   written bytes are no longer free);
     * - the tenant's `webScratchBytes` in a web pod: only the tenant's own processes and files count, never another
     *   tenant's.
     * A dead process's reservation is dropped. A directory that disappears while it is measured (a job of another
     * process that ended) counts as what was found of it. Single-tenant: always granted (unchanged). Released with
     * {@see releaseScratchBytes()}.
     */
    public function reserveScratchBytes(int $bytes, int $configuredLimitBytes): bool
    {
        if (!$this->isMultiTenantMode()) {
            return true;
        }
        $tenantId = $this->requireActiveTenant()->id;
        $tenantWebScratchBytes = $this->isWebProcess() ? $this->requireActiveTenant()->limits->webScratchBytes : null;
        $reservationsDirectory = $this->getScratchReservationsDirectory();
        $lockHandle = @fopen($reservationsDirectory . '.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
            return false;
        }
        try {
            $ownProcessId = getmypid();
            $reservedBytesByProcessId = [];
            $reservedTenantByProcessId = [];
            foreach (static::listDirectoryEntryNames($reservationsDirectory) as $reservationFileName) {
                $processId = (int)$reservationFileName;
                if ($processId === $ownProcessId) {
                    continue;
                }
                if ($processId <= 0 || !static::isProcessAlive($processId)) {
                    @unlink($reservationsDirectory . '/' . $reservationFileName);
                    continue;
                }
                $reservation = explode(' ', trim((string)@file_get_contents($reservationsDirectory . '/' . $reservationFileName)), 2);
                $reservedBytesByProcessId[$processId] = max(0, (int)$reservation[0]);
                $reservedTenantByProcessId[$processId] = $reservation[1] ?? null;
            }
            // what the temp directories hold now, per process (`<temp>/drive/<tenant>/<pid>`), all tenants and per tenant
            $writtenBytesByProcessId = [];
            $tenantWrittenBytesByProcessId = [];
            $driveTemporaryRoot = dirname($reservationsDirectory);
            foreach (static::listDirectoryEntryNames($driveTemporaryRoot) as $tenantDirectoryName) {
                if (str_starts_with($tenantDirectoryName, '.')) {
                    continue;
                }
                foreach (static::listDirectoryEntryNames($driveTemporaryRoot . '/' . $tenantDirectoryName) as $processDirectoryName) {
                    if (!ctype_digit($processDirectoryName)) {
                        continue;
                    }
                    $processId = (int)$processDirectoryName;
                    $writtenBytes = static::measureDirectoryBytes($driveTemporaryRoot . '/' . $tenantDirectoryName . '/' . $processDirectoryName);
                    $writtenBytesByProcessId[$processId] = ($writtenBytesByProcessId[$processId] ?? 0) + $writtenBytes;
                    if ($tenantDirectoryName === $tenantId) {
                        $tenantWrittenBytesByProcessId[$processId] = $writtenBytes;
                    }
                }
            }
            $podHeldBytes = $writtenBytesByProcessId[$ownProcessId] ?? 0;
            $outstandingBytes = 0;
            $tenantHeldBytes = $tenantWrittenBytesByProcessId[$ownProcessId] ?? 0;
            foreach (array_unique([...array_keys($reservedBytesByProcessId), ...array_keys($writtenBytesByProcessId)]) as $processId) {
                if ($processId === $ownProcessId) {
                    continue;
                }
                $reservedBytes = $reservedBytesByProcessId[$processId] ?? 0;
                $writtenBytes = $writtenBytesByProcessId[$processId] ?? 0;
                $podHeldBytes += max($reservedBytes, $writtenBytes);
                $outstandingBytes += max(0, $reservedBytes - $writtenBytes);
                $tenantReservedBytes = ($reservedTenantByProcessId[$processId] ?? null) === $tenantId ? $reservedBytes : 0;
                $tenantHeldBytes += max($tenantReservedBytes, $tenantWrittenBytesByProcessId[$processId] ?? 0);
            }
            if ($podHeldBytes + $bytes > $configuredLimitBytes) {
                return false;
            }
            $freeBytes = @disk_free_space($driveTemporaryRoot);
            if ($freeBytes !== false && $outstandingBytes + $bytes > (int)$freeBytes) {
                return false;
            }
            if ($tenantWebScratchBytes !== null && $tenantHeldBytes + $bytes > $tenantWebScratchBytes) {
                return false;
            }
            return @file_put_contents($reservationsDirectory . '/' . $ownProcessId, $bytes . ' ' . $tenantId) !== false;
        } catch (\Throwable) {
            // nothing measured for sure: no room
            return false;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** Gives this process's scratch reservation back */
    public function releaseScratchBytes(): void
    {
        if ($this->isMultiTenantMode()) {
            @unlink($this->getScratchReservationsDirectory() . '/' . getmypid());
        }
    }

    protected function getScratchReservationsDirectory(): string
    {
        $reservationsDirectory = rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMPORARY_DIRECTORY_NAME . '/.reservations';
        if (!is_dir($reservationsDirectory) && !@mkdir($reservationsDirectory, 0700, true) && !is_dir($reservationsDirectory)) {
            throw DriveTenantIsolationException::withMessage('The scratch reservations directory cannot be created.');
        }
        return $reservationsDirectory;
    }

    /** Whether this process serves web requests (its pod's scratch is shared by the FPM children) */
    protected function isWebProcess(): bool
    {
        return PHP_SAPI !== 'cli';
    }

    /** The bytes of the files below a directory (0 when it does not exist) */
    public static function measureDirectoryBytes(string $directory): int
    {
        $bytes = 0;
        foreach (static::listDirectoryEntryNames($directory) as $entryName) {
            $entryPath = $directory . '/' . $entryName;
            // lstat: a link is not followed; an entry removed since the listing (another process's job ended) is gone
            $entryStat = @lstat($entryPath);
            if ($entryStat === false) {
                continue;
            }
            $entryType = $entryStat['mode'] & 0170000;
            if ($entryType === 0040000) {
                $bytes += static::measureDirectoryBytes($entryPath);
            } elseif ($entryType === 0100000) {
                $bytes += (int)$entryStat['size'];
            }
        }
        return $bytes;
    }

    /**
     * The entry names of a directory (without `.` and `..`); none when it does not exist (any more) or cannot be read:
     * the temp directories of other processes change while they are measured
     *
     * @return string[]
     */
    protected static function listDirectoryEntryNames(string $directory): array
    {
        $entryNames = @scandir($directory);
        return $entryNames === false ? [] : array_values(array_diff($entryNames, ['.', '..']));
    }

    /** Deletes the `<pid>` directories of processes that no longer run (their bytes first, then their room is free) */
    protected function deleteTemporaryDirectoriesOfDeadProcesses(string $tenantTemporaryDirectory): void
    {
        foreach ((array)@scandir($tenantTemporaryDirectory) as $entryName) {
            if (!is_string($entryName) || !ctype_digit($entryName) || (int)$entryName === getmypid() || static::isProcessAlive((int)$entryName)) {
                continue;
            }
            static::deleteDirectory($tenantTemporaryDirectory . '/' . $entryName);
        }
    }

    public static function isProcessAlive(int $processId): bool
    {
        if (function_exists('posix_kill')) {
            return @posix_kill($processId, 0) || posix_get_last_error() === 1;
        }
        return is_dir('/proc/' . $processId);
    }

    /** Empties this process's temp directory of the active tenant (when it leaves the tenant: after every job and request) */
    protected function deleteOwnTemporaryDirectory(): void
    {
        if ($this->activeTenant === null) {
            return;
        }
        static::deleteDirectory($this->getTenantTemporaryDirectory($this->activeTenant->id) . '/' . getmypid());
    }

    public static function deleteDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $fileInfo) {
            $fileInfo->isDir() && !$fileInfo->isLink() ? @rmdir($fileInfo->getPathname()) : @unlink($fileInfo->getPathname());
        }
        @rmdir($directory);
    }

    /** A tenant-scoped temp file (`tempnam` in {@see getTemporaryDirectory()}) */
    public function createTemporaryFile(string $prefix): string|false
    {
        return tempnam($this->getTemporaryDirectory(), $prefix);
    }

    /**
     * No work of the tenant waits for its commit (a store delete of its objects): it would run, or be dropped, under
     * another tenant. An isolation failure, never silently discarded.
     */
    protected function assertNoPendingAfterCommitWork(): void
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        if ($driveAfterCommitService->hasPending()) {
            throw DriveTenantIsolationException::withMessage('Work of a tenant still waits for its commit while the tenant changes.');
        }
    }

    /** No transaction open on the database of `$scopeKey` (the active tenant's, or the one entered last) */
    protected function assertNoOpenTransaction(?string $scopeKey): void
    {
        if ($scopeKey === null) {
            return;
        }
        $entityManager = EntityManagerFactory::getExistingInstanceForCleanup($scopeKey);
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

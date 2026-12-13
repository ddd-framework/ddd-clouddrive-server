<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Infrastructure\Cache\Cache;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBookkeepingFailureCounts;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBookkeepingFailureCount;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueSelector;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueFailure;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLeases;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueControlEventFile;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueLeaseLostException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use Doctrine\DBAL\Connection;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueState;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueStates;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Closure;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The control store of the job queue (docs/operations.md › Job queue): leases of admitted rows, deaths per job
 * (`originUuid`), the replay ledger, the supervisors' kill records and heartbeats. It lives outside the rows a holder of
 * the database credentials writes (`delivered_at`, headers): its own schema (`controlStore.schema`, default
 * `drive_control`), reached through its own connection that is never a Core scope.
 *
 * - **Its own role.** The store is reached with the role of `PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD` (a secret
 *   of its own); host, port and database default to the service's direct ones (`PLATFORM_DB_DEFAULT_DIRECT_HOST`, …)
 *   unless `PLATFORM_DB_DRIVE_CONTROL_HOST` / `_PORT` / `_DATABASE` name others. `app:drive:schema:apply` creates the
 *   schema and tables with that role, so they are its own, and revokes PUBLIC.
 * - **Trust boundary, checked before anything is consumed** ({@see findTrustBoundaryViolation()}): the roles
 *   PostgreSQL runs the application's connections as (`session_user` / `current_user` of the pooled and the direct
 *   connection, behind a pooler the mapped backend role) must not be the control role or a member of it, not a
 *   superuser, not the schema's owner, and hold no INSERT, UPDATE, DELETE, TRUNCATE or TRIGGER right on a table of
 *   the store (`has_table_privilege`). Otherwise the store counts as not available: a holder of the application's
 *   credentials could delete a ledger entry and replay a signed row, so nothing is consumed. A boundary that cannot be
 *   proved (an application connection that cannot be asked, another server without the operator's assertion) fails
 *   closed too (`CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`).
 * - **Shared credentials** (no control role set) only in a stage of `controlStore.sharedCredentialsStages` (default
 *   dev, test, local; a `prod…` or missing stage never): the application's credentials, no trust check, an
 *   issues-log warning per process ({@see isSharedCredentialsStage()}).
 * - **Schema.** Created by `app:drive:schema:apply` ({@see buildSchemaStatements()}).
 * - **Before the schema (or unreachable, or untrusted).** {@see isAvailable()} is false: the consumers fetch nothing
 *   (fail closed: no job runs without its replay, age and death checks), an issues-log error with the reason's code
 *   ({@see DriveControlStoreUnavailableException}: auth failed, unreachable, schema missing, trust boundary) at once
 *   for a new reason and at most every {@see UNAVAILABLE_LOG_INTERVAL_SECONDS} for the same one. Checked again after {@see AVAILABILITY_RECHECK_SECONDS}; a verified
 *   store again after {@see TRUST_RECHECK_SECONDS}.
 * - **Bounded.** Connect timeout {@see CONNECT_TIMEOUT_SECONDS}, statements end after {@see STATEMENT_TIMEOUT_MILLISECONDS}.
 */
class DriveControlStoreService extends Service
{
    public const string ENV_PREFIX = 'PLATFORM_DB_DRIVE_CONTROL_';

    public const string DEFAULT_SCHEMA = 'drive_control';

    public const int AVAILABILITY_RECHECK_SECONDS = 30;

    /**
     * Seconds a failed read of the store (a breaker state, an identity claim) is remembered, in process and in the
     * pool's cache ({@see READ_FAILURE_MEMO_KEY}): the requests meanwhile answer from what they know (the breaker's
     * stale state, a verified identity) or 503 at once, instead of each waiting for the statement timeout
     */
    public const int READ_FAILURE_MEMO_SECONDS = 5;

    public const string READ_FAILURE_MEMO_KEY = 'clouddrive.platform.controlstore.readfailure';

    /**
     * Seconds a failed read keeps the store in recovery after its memo ran out: the next read is a single flight
     * ({@see beginStoreRead()}): one caller asks the store, the memo extended over its attempt, the others answer from
     * the memo; a successful read ends the recovery ({@see noteStoreReadSucceeded()})
     */
    public const int READ_RECOVERY_SECONDS = 60;

    public const string READ_RECOVERY_KEY = 'clouddrive.platform.controlstore.readrecovery';

    public const string READ_PROBE_LOCK_KEY = 'clouddrive.platform.controlstore.readprobe';

    public const int UNAVAILABLE_LOG_INTERVAL_SECONDS = 600;

    public const int CONNECT_TIMEOUT_SECONDS = 3;

    public const int STATEMENT_TIMEOUT_MILLISECONDS = 10000;

    /** Seconds after which a verified store's trust boundary is checked again */
    public const int TRUST_RECHECK_SECONDS = 300;

    /** The rights an application role must not hold on a table of the store */
    public const string FORBIDDEN_TABLE_PRIVILEGES = 'INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER';

    /** The rights an application role must not hold on any column of a table of the store */
    public const string FORBIDDEN_COLUMN_PRIVILEGES = 'INSERT, UPDATE, REFERENCES';

    /** The search path of the control connection: built-ins only, never a schema another role can create in */
    public const string TRUSTED_SEARCH_PATH = 'pg_catalog, pg_temp';

    /** The pooled application connection (`PLATFORM_DB_DEFAULT_HOST` / `_PORT`) */
    public const string APPLICATION_CONNECTION_DEFAULT = 'DEFAULT';

    /** The direct application connection (`PLATFORM_DB_DEFAULT_DIRECT_HOST` / `_DIRECT_PORT`, Core's named locks) */
    public const string APPLICATION_CONNECTION_DIRECT = 'DIRECT';

    /** The application connections whose effective roles the trust check reads */
    public const array APPLICATION_CONNECTION_NAMES = [self::APPLICATION_CONNECTION_DEFAULT, self::APPLICATION_CONNECTION_DIRECT];

    /**
     * The operator's assertion that the application's credentials reach no role of a control store on another server
     * (bool, default false; {@see findTrustBoundaryViolation()})
     */
    public const string SEPARATE_SERVER_ASSERTION_SETTING = 'CloudDrive.Server.settings.controlStore.applicationCredentialsCannotReachControlServer';

    /** Stages that may run on shared credentials when the setting names none */
    public const array DEFAULT_SHARED_CREDENTIALS_STAGES = ['dev', 'test', 'local'];

    /** The tables of the control store, in creation order */
    /** {@see claimTenantDatabaseIdentity()}: the tenant holds another database */
    public const string TENANT_DATABASE_MOVED_SUFFIX = ':moved';

    public const array TABLE_NAMES = ['leases', 'deaths', 'replay_ledger', 'kills', 'heartbeats', 'failures'];

    /**
     * The tables only multi-tenant mode needs (3.0): required there, checked for writers in every mode (a single-tenant
     * store without them stays available until its next schema apply)
     */
    /** The cap of the doubling of a breaker's probe backoff (2^16 × the first probe exceeds any maximum) */
    public const int MAX_PROBE_BACKOFF_EXPONENT = 16;

    public const array MULTI_TENANT_TABLE_NAMES = ['tenant_queues', 'tenant_databases', 'tenant_breakers', 'tenant_admissions', 'tenant_queue_deaths', 'tenant_queue_pauses', 'tenant_bookkeeping_failures', 'tenant_admission_ends', 'maintenance_rounds'];

    /** How long an ended admission stays known for a late kill event ({@see tenant_admission_ends}) */
    public const int ADMISSION_END_RETENTION_SECONDS = 86400;

    /** Bookkeeping operations counted by {@see recordBookkeepingFailure()} */
    public const string BOOKKEEPING_HINT_EMPTY = 'hint_empty';

    public const string BOOKKEEPING_HINT_WORK = 'hint_work';

    /**
     * Deaths of a tenant's jobs on one queue within the queue's window ({@see getQueueQuarantineWindowSeconds()}) that
     * pause the tenant there for {@see QUEUE_QUARANTINE_SECONDS}
     */
    public const int QUEUE_QUARANTINE_DEATHS = 3;

    /** How long a tenant's queue stays paused once its deaths reached {@see QUEUE_QUARANTINE_DEATHS} (persisted, never shortened) */
    public const int QUEUE_QUARANTINE_SECONDS = 1800;

    /** The window's margin per death over the queue's handle deadline (a death is recorded up to this late) */
    public const int QUEUE_QUARANTINE_DEATH_MARGIN_SECONDS = 120;

    /** The window's extra seconds beyond three deaths at the handle deadline */
    public const int QUEUE_QUARANTINE_WINDOW_EXTRA_SECONDS = 600;

    /** Leases one prune statement deletes at most */
    public const int LEASE_PRUNE_BATCH_SIZE = 10000;

    /** Prune statements of one kind of lease per maintenance run at most (1,000,000 rows per run) */
    public const int MAX_LEASE_PRUNE_BATCHES = 100;

    /** A failed job any retry may send back (`--all` or `--id`) */
    public const string RETRY_SCOPE_ANY = 'ANY';

    /** A failed job only a retry naming it may send back (`--id`: a job refused as REPEATED_WORKER_DEATH) */
    public const string RETRY_SCOPE_BY_ID = 'BY_ID';

    public const string FAILURE_REASON_HANDLER_FAILED = 'HANDLER_FAILED';

    public const string FAILURE_REASON_DELIVERY_LIMIT = 'DELIVERY_LIMIT';

    /** The ledger outcome of a failed job an operator discarded (`app:drive:queue:discard-failed`): it never runs */
    public const string LEDGER_OUTCOME_DISCARDED = 'DISCARDED';

    /** {@see attachMessageToLease()}: the row is the lease's now */
    public const string ATTACH_RESULT_ATTACHED = 'ATTACHED';

    /** {@see attachMessageToLease()}: the uuid completed before (in the ledger): the row is refused REPLAYED */
    public const string ATTACH_RESULT_REPLAYED = 'REPLAYED';

    /** {@see attachMessageToLease()}: another live lease holds the uuid: the row is left unhandled (back after `redeliver_timeout`) */
    public const string ATTACH_RESULT_HELD_BY_LIVE_LEASE = 'HELD_BY_LIVE_LEASE';

    /**
     * Multi-tenant: the fetch admission the row was fetched under expired or was removed before the attach (its holder
     * no longer holds capacity): no lease is written, the row goes back unhandled
     */
    public const string ATTACH_RESULT_ADMISSION_EXPIRED = 'ADMISSION_EXPIRED';

    protected ?Connection $controlStoreConnection = null;

    /** Unix seconds until which a failed read of the store is remembered in this process */
    protected int $readFailureRememberedUntil = 0;

    /** Unix seconds until which the store is in recovery for this process ({@see READ_RECOVERY_SECONDS}) */
    protected int $readRecoveryUntil = 0;

    /** The token of the pool's read-probe lock this process holds ({@see beginStoreRead()}) */
    protected ?string $readProbeLockToken = null;

    protected ?bool $isAvailableMemo = null;

    protected int $availabilityCheckedAt = 0;

    protected int $unavailableLoggedAt = 0;

    /** The reason code of the last unavailable check (null: available or not checked) */
    protected ?string $unavailableReasonCode = null;

    /** The detail of {@see $unavailableReasonCode} */
    protected string $unavailableReasonDetail = '';

    /** {@see findUnavailableReasonWithoutLogging()}: nothing goes to the issues log */
    protected bool $isUnavailableLogSuppressed = false;

    /** The reason code last written to the issues log: a new reason is logged at once, the same one every 10 minutes */
    protected ?string $unavailableLoggedReasonCode = null;

    protected bool $isSharedCredentialsWarningLogged = false;

    /**
     * Remembers a failed read of the store for {@see READ_FAILURE_MEMO_SECONDS} (process and pool cache), and puts the
     * store in recovery for {@see READ_RECOVERY_SECONDS}
     */
    public function rememberReadFailure(): void
    {
        $this->releaseReadProbeLock();
        $this->extendReadFailureMemo(self::READ_FAILURE_MEMO_SECONDS);
        $this->readRecoveryUntil = time() + self::READ_RECOVERY_SECONDS;
        try {
            $this->getCache()->set(self::READ_RECOVERY_KEY, $this->readRecoveryUntil, self::READ_RECOVERY_SECONDS);
        } catch (Throwable) {
        }
    }

    /**
     * Whether this caller reads the store now (false: answer from what is known). False while a failure is remembered;
     * in recovery after it ran out, true for one caller only (the pool's lock where the cache holds locks, else the
     * first to extend the memo): the memo is extended over its attempt (the statement timeout), so the others answer
     * from it meanwhile instead of each waiting for the timeout. Its failure re-arms the memo
     * ({@see rememberReadFailure()}), its success ends the recovery ({@see noteStoreReadSucceeded()}).
     */
    public function beginStoreRead(): bool
    {
        if ($this->isReadFailureRemembered()) {
            return false;
        }
        if (!$this->isInReadRecovery()) {
            return true;
        }
        $attemptSeconds = intdiv(self::STATEMENT_TIMEOUT_MILLISECONDS, 1000) + self::CONNECT_TIMEOUT_SECONDS + 1;
        try {
            $cache = $this->getCache();
            if ($cache->canHoldLocks()) {
                $this->readProbeLockToken = $cache->acquireLock(self::READ_PROBE_LOCK_KEY, $attemptSeconds);
                if ($this->readProbeLockToken === null) {
                    // another worker of the pool asks the store now
                    return false;
                }
            }
        } catch (Throwable) {
        }
        $this->extendReadFailureMemo($attemptSeconds);
        return true;
    }

    /** A read of the store succeeded: a recovery and its memo end (the pool answers from the store again) */
    public function noteStoreReadSucceeded(): void
    {
        $this->releaseReadProbeLock();
        if ($this->readRecoveryUntil === 0 && $this->readFailureRememberedUntil === 0 && !$this->isInReadRecovery()) {
            return;
        }
        $this->readRecoveryUntil = 0;
        $this->readFailureRememberedUntil = 0;
        try {
            $cache = $this->getCache();
            $cache->delete(self::READ_RECOVERY_KEY);
            $cache->delete(self::READ_FAILURE_MEMO_KEY);
        } catch (Throwable) {
        }
    }

    /** Whether a failed read put the store in recovery within {@see READ_RECOVERY_SECONDS} (process or pool cache) */
    protected function isInReadRecovery(): bool
    {
        $now = time();
        if ($this->readRecoveryUntil > $now) {
            return true;
        }
        try {
            $recoveryUntil = $this->getCache()->get(self::READ_RECOVERY_KEY);
        } catch (Throwable) {
            return false;
        }
        return is_int($recoveryUntil) && $recoveryUntil > $now;
    }

    /** The cache the workers of a pool share the store's read state through (the memo, the recovery, the probe lock) */
    protected function getCache(): Cache
    {
        return Cache::instance();
    }

    protected function releaseReadProbeLock(): void
    {
        if ($this->readProbeLockToken === null) {
            return;
        }
        try {
            $this->getCache()->releaseLock(self::READ_PROBE_LOCK_KEY, $this->readProbeLockToken);
        } catch (Throwable) {
        }
        $this->readProbeLockToken = null;
    }

    protected function extendReadFailureMemo(int $seconds): void
    {
        $this->readFailureRememberedUntil = time() + $seconds;
        try {
            $this->getCache()->set(self::READ_FAILURE_MEMO_KEY, $this->readFailureRememberedUntil, $seconds);
        } catch (Throwable) {
        }
    }

    /**
     * Whether a read of the store failed within {@see READ_FAILURE_MEMO_SECONDS} (this process, or another worker of
     * the pool through the cache; without a shared cache each process learns it by its own first failed read)
     */
    public function isReadFailureRemembered(): bool
    {
        $now = time();
        if ($this->readFailureRememberedUntil > $now) {
            return true;
        }
        try {
            $rememberedUntil = $this->getCache()->get(self::READ_FAILURE_MEMO_KEY);
        } catch (Throwable) {
            return false;
        }
        // the pool's memo is read each time, never copied into this process: a recovery another worker saw ends it here too
        return is_int($rememberedUntil) && $rememberedUntil > $now;
    }

    /**
     * Whether the control store is reachable and has its tables; memoised per process, rechecked after
     * {@see AVAILABILITY_RECHECK_SECONDS} when it was not.
     */
    public function isAvailable(): bool
    {
        $secondsSinceCheck = time() - $this->availabilityCheckedAt;
        if (($this->isAvailableMemo === true && $secondsSinceCheck < self::TRUST_RECHECK_SECONDS)
            || ($this->isAvailableMemo === false && $secondsSinceCheck < self::AVAILABILITY_RECHECK_SECONDS)) {
            return $this->isAvailableMemo;
        }
        $this->availabilityCheckedAt = time();
        try {
            $missingTableCount = (int)$this->getConnection()->fetchOne(
                'SELECT pg_catalog.count(*) FROM pg_catalog.unnest(CAST(? AS text[])) AS expected(name) WHERE pg_catalog.to_regclass(? || \'.\' || expected.name) IS NULL',
                ['{' . implode(',', $this->getRequiredTableNames()) . '}', $this->getSchemaName()]
            );
            $trustBoundaryViolation = $missingTableCount === 0 ? $this->findTrustBoundaryViolation() : null;
            $notWritableReason = $missingTableCount === 0 && $trustBoundaryViolation === null ? $this->findNotWritableReason() : null;
            $this->isAvailableMemo = $missingTableCount === 0 && $trustBoundaryViolation === null && $notWritableReason === null;
            $this->unavailableReasonCode = null;
            if ($missingTableCount > 0) {
                $this->logUnavailable(DriveControlStoreUnavailableException::REASON_SCHEMA_MISSING, 'the tables of schema ' . $this->getSchemaName() . ' are missing (run app:drive:schema:apply)');
            } elseif ($trustBoundaryViolation !== null) {
                $this->logUnavailable(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_VIOLATED, 'its trust boundary is not kept: ' . $trustBoundaryViolation);
            } elseif ($notWritableReason !== null) {
                $this->logUnavailable(DriveControlStoreUnavailableException::REASON_NOT_WRITABLE, $notWritableReason);
            }
        } catch (DriveControlStoreUnavailableException $driveControlStoreUnavailableException) {
            // the trust check could not prove the boundary (its own reason code)
            $this->isAvailableMemo = false;
            $this->logUnavailable($driveControlStoreUnavailableException->reasonCode, $driveControlStoreUnavailableException->reasonDetail);
        } catch (Throwable $throwable) {
            $this->isAvailableMemo = false;
            $this->resetConnection();
            $this->logUnavailable(DriveControlStoreUnavailableException::findReasonCodeOfThrowable($throwable), $throwable::class . ': ' . $throwable->getMessage());
        }
        return $this->isAvailableMemo;
    }

    /**
     * Why the store cannot be written although it answers; null when it can: a server in recovery (a standby, e.g. after
     * a failover the connection still points at the old primary), or a table of the store the control role may not
     * INSERT, UPDATE or DELETE. An empty poll writes nothing (from 2.0.1), so this check stands in for the write probe a
     * lease before every fetch was: a store that only answers reads makes the consumers fetch nothing, instead of
     * fetching rows they cannot admit.
     */
    public function findNotWritableReason(): ?string
    {
        $connection = $this->getConnection();
        if ((bool)$connection->fetchOne('SELECT pg_catalog.pg_is_in_recovery()')) {
            return 'the server is in recovery (a read-only standby)';
        }
        $tableNamesWithoutWriteRights = $connection->fetchFirstColumn(
            'SELECT expected.name FROM pg_catalog.unnest(CAST(? AS text[])) AS expected(name)
             WHERE NOT (pg_catalog.has_table_privilege(? || \'.\' || expected.name, \'INSERT\')
                AND pg_catalog.has_table_privilege(? || \'.\' || expected.name, \'UPDATE\')
                AND pg_catalog.has_table_privilege(? || \'.\' || expected.name, \'DELETE\'))
             ORDER BY expected.name',
            ['{' . implode(',', $this->getRequiredTableNames()) . '}', $this->getSchemaName(), $this->getSchemaName(), $this->getSchemaName()]
        );
        if ($tableNamesWithoutWriteRights !== []) {
            return 'the control role may not INSERT, UPDATE and DELETE ' . $this->getSchemaName() . '.' . implode(', ' . $this->getSchemaName() . '.', $tableNamesWithoutWriteRights);
        }
        return null;
    }

    /**
     * Marks the store not available for {@see AVAILABILITY_RECHECK_SECONDS} after a control statement failed on a
     * fetched row (a write refused, a lost connection): the consumers fetch nothing until the next check, so a row is
     * not fetched again and again while its admission cannot be written. Logs the reason (throttled like
     * {@see isAvailable()}).
     */
    public function markUnavailableAfterFailure(Throwable $throwable): void
    {
        $this->resetConnection();
        $this->isAvailableMemo = false;
        $this->availabilityCheckedAt = time();
        $this->logUnavailable(DriveControlStoreUnavailableException::findReasonCodeOfThrowable($throwable), $throwable::class . ': ' . $throwable->getMessage());
    }

    /**
     * @throws DriveQueueControlException the store is not available: a check that cannot run must never answer "no
     *                                    objection" (the caller releases the row)
     */
    protected function requireAvailable(string $operation): void
    {
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: ' . $operation . ' cannot be checked');
        }
    }

    /**
     * Checks the store now on a new connection (a real login with the credentials of the process), without the issues
     * log (a readiness probe, `app:drive:queue:check-control-store`): null when it is available, else
     * `<REASON_CODE>: <detail>` ({@see DriveControlStoreUnavailableException::REASON_CODES}).
     */
    public function findUnavailableReasonWithoutLogging(): ?string
    {
        $this->resetConnection();
        $this->forgetAvailability();
        $this->isUnavailableLogSuppressed = true;
        try {
            return $this->isAvailable() ? null : $this->unavailableReasonCode . ': ' . $this->unavailableReasonDetail;
        } finally {
            $this->isUnavailableLogSuppressed = false;
        }
    }

    /**
     * Why the store was not available at its last check: one of the {@see DriveControlStoreUnavailableException}
     * REASON_* codes; null when it was available or not checked yet.
     */
    public function getUnavailableReasonCode(): ?string
    {
        return $this->unavailableReasonCode;
    }

    /**
     * Why the application's database credentials could change the store (docs/operations.md › Job queue › Control
     * store role); null when they cannot, or when this stage runs on shared credentials.
     *
     * Checked against the roles PostgreSQL really runs the application as, not the configured login names: each
     * application connection ({@see APPLICATION_CONNECTION_NAMES}: the pooled one and the direct one, opened as Core
     * opens them) is opened with the process's credentials and asked for its `session_user` and `current_user` (behind
     * a pooler that maps the login to a backend role, `user=` of PgBouncer, these are the backend role). Each of them,
     * and the configured login name when a role of that name exists on the store's server, is checked with every role
     * it can act as ({@see findApplicationRoleViolation()}).
     *
     * **Fail closed** ({@see DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED}, thrown): no
     * application connection configured at all (`PLATFORM_DB_DEFAULT_HOST` and `_DIRECT_HOST` empty); an application
     * connection that cannot be opened or asked; an effective role that is missing on the store's server
     * while the connection reaches that server; a connection that reaches **another server** than the store (its
     * `pg_control_system()` identifier differs, or either side may not read it), unless the operator asserts
     * `controlStore.applicationCredentialsCannotReachControlServer` ({@see SEPARATE_SERVER_ASSERTION_SETTING}): there
     * the effective roles that exist on the store's server are still checked, the rest cannot be.
     *
     * @throws DriveControlStoreUnavailableException the boundary cannot be verified (REASON_TRUST_BOUNDARY_UNVERIFIED)
     */
    public function findTrustBoundaryViolation(): ?string
    {
        if (!$this->hasOwnCredentials()) {
            if (!$this->isSharedCredentialsStage()) {
                return 'no role of its own (set ' . self::ENV_PREFIX . 'USER and ' . self::ENV_PREFIX . 'PASSWORD); shared credentials are refused in stage ' . (Config::getStage() ?? '(none)');
            }
            $this->logSharedCredentialsWarning();
            return null;
        }
        $connection = $this->getConnection();
        $controlRoleName = (string)$connection->fetchOne('SELECT current_user');
        $controlServerIdentity = $this->findServerIdentity($connection);
        $isSeparateServerAsserted = Config::get(self::SEPARATE_SERVER_ASSERTION_SETTING) === true;
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            // multi-tenant: there is no application connection of the platform; each tenant's roles are checked when a
            // process first enters the tenant ({@see findTenantTrustBoundaryViolation()})
            return null;
        }
        $checkedConnectionCount = 0;
        foreach (self::APPLICATION_CONNECTION_NAMES as $connectionName) {
            $loginRoleName = (string)(Config::getEnv('PLATFORM_DB_DEFAULT_USER') ?: '');
            $applicationConnection = $this->openApplicationConnection($connectionName);
            if ($applicationConnection === null) {
                // not configured in this process: the application has no such connection to use
                continue;
            }
            $checkedConnectionCount++;
            try {
                $connectionViolation = $this->findConnectionTrustBoundaryViolation($applicationConnection, $connectionName, $loginRoleName, $controlRoleName, $controlServerIdentity, $isSeparateServerAsserted);
            } finally {
                try {
                    $applicationConnection->close();
                } catch (Throwable) {
                }
            }
            if ($connectionViolation !== null) {
                return $connectionViolation;
            }
        }
        if ($checkedConnectionCount === 0) {
            // no application connection is configured in the environment (PLATFORM_DB_DEFAULT_HOST and _DIRECT_HOST
            // empty): the application reaches its database some other way, whose roles this check cannot see
            throw DriveControlStoreUnavailableException::withReason(
                DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED,
                'no application connection to ask: PLATFORM_DB_DEFAULT_HOST and PLATFORM_DB_DEFAULT_DIRECT_HOST are empty'
            );
        }
        return null;
    }

    /**
     * Multi-tenant: the trust boundary for one tenant, checked on the connection of its active scope when a process
     * first enters it (per generation): its effective roles and its login role (`db/user` of its secret) must reach no
     * write on the store, exactly as an application role in single-tenant mode ({@see findTrustBoundaryViolation()}).
     * The store needs a role of its own here (shared credentials are refused in every stage).
     *
     * @param Closure(bool): void|null $controlStoreTimeReporter told, query by query, whether the check asks the store
     * (`true`, the platform's time) or the tenant's connection (`false`, the tenant's); it ends on the store's side
     * @throws DriveControlStoreUnavailableException the boundary cannot be verified (REASON_TRUST_BOUNDARY_UNVERIFIED)
     */
    public function findTenantTrustBoundaryViolation(string $tenantId, Connection $tenantConnection, string $loginRoleName, ?Closure $controlStoreTimeReporter = null): ?string
    {
        if (!$this->hasOwnCredentials()) {
            return 'no role of its own (set ' . self::ENV_PREFIX . 'USER and ' . self::ENV_PREFIX . 'PASSWORD): multi-tenant mode refuses shared credentials';
        }
        $controlStoreTimeReporter?->__invoke(true);
        $connection = $this->getConnection();
        $controlRoleName = (string)$connection->fetchOne('SELECT current_user');
        $controlServerIdentity = $this->findServerIdentity($connection);
        return $this->findConnectionTrustBoundaryViolation(
            $tenantConnection,
            'of tenant ' . $tenantId,
            $loginRoleName,
            $controlRoleName,
            $controlServerIdentity,
            Config::get(self::SEPARATE_SERVER_ASSERTION_SETTING) === true,
            $controlStoreTimeReporter
        );
    }

    /**
     * The trust boundary of one application connection (left open; its caller closes it): its `session_user` and
     * `current_user`, and the login role when a role of that name exists on the store's server, each with every role
     * it can act as. Fails closed as {@see findTrustBoundaryViolation()} describes. A reporter is told `false` while the
     * application connection is asked and `true` while the store is.
     *
     * @throws DriveControlStoreUnavailableException REASON_TRUST_BOUNDARY_UNVERIFIED
     */
    protected function findConnectionTrustBoundaryViolation(
        Connection $applicationConnection,
        string $connectionName,
        string $loginRoleName,
        string $controlRoleName,
        ?string $controlServerIdentity,
        bool $isSeparateServerAsserted,
        ?Closure $controlStoreTimeReporter = null
    ): ?string {
        try {
            $controlStoreTimeReporter?->__invoke(false);
            $sessionRoles = $applicationConnection->fetchAssociative('SELECT session_user AS session_role, current_user AS current_role');
            $applicationServerIdentity = $this->findServerIdentity($applicationConnection);
            $controlStoreTimeReporter?->__invoke(true);
        } catch (Throwable $throwable) {
            $driveControlStoreUnavailableException = DriveControlStoreUnavailableException::withReason(
                DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED,
                "the application connection {$connectionName} (login {$loginRoleName}) cannot be opened or asked for its roles: " . $throwable::class . ': ' . $throwable->getMessage()
            );
            $driveControlStoreUnavailableException->isApplicationConnectionFailure = true;
            throw $driveControlStoreUnavailableException;
        }
        $isSameServer = $controlServerIdentity !== null && $applicationServerIdentity === $controlServerIdentity;
        $effectiveRoleNames = array_values(array_unique(array_filter([(string)($sessionRoles['session_role'] ?? ''), (string)($sessionRoles['current_role'] ?? '')])));
        if ($effectiveRoleNames === []) {
            throw DriveControlStoreUnavailableException::withReason(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, "the application connection {$connectionName} named no role");
        }
        $checkedRoleNames = $effectiveRoleNames;
        if ($loginRoleName !== '' && !in_array($loginRoleName, $checkedRoleNames, true) && $this->isRoleOfServer($loginRoleName)) {
            // a pooler maps the login to another role; a role of the login's name on the store's server would take
            // the same credentials on a direct login
            $checkedRoleNames[] = $loginRoleName;
        }
        foreach ($checkedRoleNames as $checkedRoleName) {
            $roleLabel = "the application role {$checkedRoleName}" . ($checkedRoleName === $loginRoleName ? '' : " (connection {$connectionName}, login {$loginRoleName})");
            if ($checkedRoleName === $controlRoleName) {
                return "{$roleLabel} is the control role";
            }
            if (!$this->isRoleOfServer($checkedRoleName)) {
                if ($isSameServer) {
                    throw DriveControlStoreUnavailableException::withReason(
                        DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED,
                        "{$roleLabel} is not a role of the store's server although the connection reaches it"
                    );
                }
                continue;
            }
            $roleViolation = $this->findApplicationRoleViolation($checkedRoleName, $controlRoleName);
            if ($roleViolation !== null) {
                return "{$roleLabel} {$roleViolation}";
            }
        }
        if (!$isSameServer && !$isSeparateServerAsserted) {
            throw DriveControlStoreUnavailableException::withReason(
                DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED,
                "the application connection {$connectionName} (as " . implode(', ', $effectiveRoleNames) . ') '
                . ($controlServerIdentity === null || $applicationServerIdentity === null
                    ? 'cannot be told apart from the store\'s server (pg_control_system() is not readable)'
                    : 'reaches another server than the store')
                . ': what its credentials reach there cannot be checked; assert it with the setting '
                . self::SEPARATE_SERVER_ASSERTION_SETTING . ' (docs/operations.md › Control store role)'
            );
        }
        return null;
    }

    /**
     * Why an application role (an effective role of an application connection) could change the store, through itself
     * or any role it can act as (inherited roles and those it may `SET ROLE` to: `pg_has_role … 'MEMBER'`); null when
     * it cannot. Role-wide reasons first (superuser, the control role, CREATEROLE), then the rights on the store.
     */
    protected function findApplicationRoleViolation(string $applicationRoleName, string $controlRoleName): ?string
    {
        $assumableRoles = $this->getConnection()->fetchAllAssociative(
            'SELECT role.oid, role.rolname, role.rolsuper, role.rolcreaterole FROM pg_catalog.pg_roles role WHERE pg_catalog.pg_has_role(?, role.oid, \'MEMBER\') ORDER BY role.rolname = ? DESC, role.rolname',
            [$applicationRoleName, $applicationRoleName]
        );
        foreach ([true, false] as $isRoleWidePass) {
            foreach ($assumableRoles as $assumableRole) {
                $roleViolation = $isRoleWidePass
                    ? $this->findRoleWideViolation((string)$assumableRole['rolname'], (bool)$assumableRole['rolsuper'], (bool)$assumableRole['rolcreaterole'], $controlRoleName)
                    : $this->findRoleViolation((string)$assumableRole['rolname']);
                if ($roleViolation === null) {
                    continue;
                }
                return ((string)$assumableRole['rolname'] === $applicationRoleName ? '' : '(as ' . $assumableRole['rolname'] . ') ') . $roleViolation;
            }
        }
        return null;
    }

    /** Whether a role of this name exists on the store's server */
    protected function isRoleOfServer(string $roleName): bool
    {
        return $this->getConnection()->fetchOne('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?', [$roleName]) !== false;
    }

    /**
     * The identity of the PostgreSQL cluster a connection reaches (`system_identifier` of `pg_control_system()`, the
     * same on a primary and its standbys); null when the connection's role may not read it.
     */
    public function findServerIdentity(Connection $connection): ?string
    {
        if (!(bool)$connection->fetchOne('SELECT pg_catalog.has_function_privilege(\'pg_catalog.pg_control_system()\', \'EXECUTE\')')) {
            return null;
        }
        $systemIdentifier = $connection->fetchOne('SELECT system_identifier::text FROM pg_catalog.pg_control_system()');
        return is_string($systemIdentifier) && $systemIdentifier !== '' ? $systemIdentifier : null;
    }

    /**
     * Opens an application connection ({@see APPLICATION_CONNECTION_NAMES}) as Core opens it, with the process's
     * credentials (`PLATFORM_DB_DEFAULT_USER` / `_PASSWORD` / `_DATABASE`): DEFAULT on `PLATFORM_DB_DEFAULT_HOST` /
     * `_PORT` (the pooled one), DIRECT on `PLATFORM_DB_DEFAULT_DIRECT_HOST` / `_DIRECT_PORT` (default 5432, Core's named
     * locks). Null when its host is not configured. The caller closes it.
     */
    protected function openApplicationConnection(string $connectionName): ?Connection
    {
        $isDirect = $connectionName === self::APPLICATION_CONNECTION_DIRECT;
        $host = (string)(Config::getEnv($isDirect ? 'PLATFORM_DB_DEFAULT_DIRECT_HOST' : 'PLATFORM_DB_DEFAULT_HOST') ?: '');
        if ($host === '') {
            return null;
        }
        $port = (string)(Config::getEnv($isDirect ? 'PLATFORM_DB_DEFAULT_DIRECT_PORT' : 'PLATFORM_DB_DEFAULT_PORT') ?: '5432');
        return DriverManager::getConnection([
            'driverClass' => PdoPgSqlDriver::class,
            'host' => $host,
            'port' => (int)$port,
            'dbname' => (string)(Config::getEnv('PLATFORM_DB_DEFAULT_DATABASE') ?: ''),
            'user' => (string)(Config::getEnv('PLATFORM_DB_DEFAULT_USER') ?: ''),
            'password' => (string)(Config::getEnv('PLATFORM_DB_DEFAULT_PASSWORD') ?: ''),
            'application_name' => 'clouddrive-control-store-trust-check',
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => self::CONNECT_TIMEOUT_SECONDS,
            PdoPgSqlDriver::PARAM_TCP_USER_TIMEOUT_MILLISECONDS => self::STATEMENT_TIMEOUT_MILLISECONDS,
        ]);
    }

    /**
     * Why a role the application role can act as is out of bounds as a whole: a superuser, the control role itself,
     * CREATEROLE (on PostgreSQL 15 it can grant itself any non-superuser membership; from 16 only with the ADMIN option,
     * which `pg_has_role … 'MEMBER'` already counts, but it is refused on every version: an application role has no
     * business creating roles); null otherwise.
     *
     * BYPASSRLS is no violation: the store's tables have no row security, so it confers no right on them, and every
     * write right is read with `has_table_privilege` / `has_any_column_privilege` ({@see findRoleViolation()}).
     * Managed PostgreSQL platforms hand it to their default roles; refusing it would fail such hosts for no gain.
     */
    protected function findRoleWideViolation(string $roleName, bool $isSuperuser, bool $canCreateRoles, string $controlRoleName): ?string
    {
        if ($isSuperuser) {
            return 'is a superuser';
        }
        if ($roleName === $controlRoleName) {
            return "is a member of the control role {$controlRoleName}";
        }
        if ($canCreateRoles) {
            return 'may create roles (CREATEROLE: it can grant itself a membership)';
        }
        return null;
    }

    /**
     * Why one role the application role can act as could change the store; null when it cannot: the schema's owner,
     * CREATE on the schema, a table it owns or may write ({@see FORBIDDEN_TABLE_PRIVILEGES}), a column it may write
     * ({@see FORBIDDEN_COLUMN_PRIVILEGES}), a sequence of the schema it owns or may set (UPDATE).
     */
    protected function findRoleViolation(string $roleName): ?string
    {
        $connection = $this->getConnection();
        $schemaName = $this->getSchemaName();
        $schemaRights = $connection->fetchAssociative(
            'SELECT namespace.nspowner = role.oid AS is_owner, pg_catalog.has_schema_privilege(role.oid, namespace.oid, \'CREATE\') AS may_create
             FROM pg_catalog.pg_namespace namespace, pg_catalog.pg_roles role WHERE namespace.nspname = ? AND role.rolname = ?',
            [$schemaName, $roleName]
        );
        if ($schemaRights !== false && (bool)$schemaRights['is_owner']) {
            return "owns the schema {$schemaName}";
        }
        if ($schemaRights !== false && (bool)$schemaRights['may_create']) {
            return "may create objects in the schema {$schemaName}";
        }
        foreach ([...self::TABLE_NAMES, ...self::MULTI_TENANT_TABLE_NAMES] as $tableName) {
            $tableRights = $connection->fetchAssociative(
                'SELECT pg_catalog.pg_has_role(?, class.relowner, \'MEMBER\') AS is_owner,
                        pg_catalog.has_table_privilege(?, class.oid, ?) AS may_write_table,
                        pg_catalog.has_any_column_privilege(?, class.oid, ?) AS may_write_column
                 FROM pg_catalog.pg_class class JOIN pg_catalog.pg_namespace namespace ON namespace.oid = class.relnamespace
                 WHERE namespace.nspname = ? AND class.relname = ?',
                [$roleName, $roleName, self::FORBIDDEN_TABLE_PRIVILEGES, $roleName, self::FORBIDDEN_COLUMN_PRIVILEGES, $schemaName, $tableName]
            );
            if ($tableRights === false) {
                continue;
            }
            if ((bool)$tableRights['is_owner']) {
                return "owns {$schemaName}.{$tableName}";
            }
            if ((bool)$tableRights['may_write_table'] || (bool)$tableRights['may_write_column']) {
                return "may write {$schemaName}.{$tableName}";
            }
        }
        // the sequences of the store (kills.kill_id): their owner, or UPDATE (setval) moves a sequence onto ids in use,
        // so the supervisors' kill records fail
        $sequenceRights = $connection->fetchAllAssociative(
            'SELECT class.relname AS sequence_name, pg_catalog.pg_has_role(?, class.relowner, \'MEMBER\') AS is_owner,
                    pg_catalog.has_sequence_privilege(?, class.oid, \'UPDATE\') AS may_update
             FROM pg_catalog.pg_class class JOIN pg_catalog.pg_namespace namespace ON namespace.oid = class.relnamespace
             WHERE namespace.nspname = ? AND class.relkind = \'S\' ORDER BY class.relname',
            [$roleName, $roleName, $schemaName]
        );
        foreach ($sequenceRights as $sequenceRight) {
            if ((bool)$sequenceRight['is_owner']) {
                return "owns {$schemaName}.{$sequenceRight['sequence_name']}";
            }
            if ((bool)$sequenceRight['may_update']) {
                return "may set {$schemaName}.{$sequenceRight['sequence_name']}";
            }
        }
        return null;
    }

    /**
     * The configured login names of the application (`PLATFORM_DB_DEFAULT_USER`, `PLATFORM_DB_DEFAULT_DIRECT_USER`).
     *
     * @deprecated since 2.0.2: the trust check no longer goes by login names (a pooler may map a login to another
     *     role); it reads the effective roles of the application connections ({@see findTrustBoundaryViolation()}).
     * @return string[]
     */
    public function getApplicationRoleNames(): array
    {
        $applicationRoleNames = [];
        foreach (['PLATFORM_DB_DEFAULT_USER', 'PLATFORM_DB_DEFAULT_DIRECT_USER'] as $variableName) {
            $roleName = (string)(Config::getEnv($variableName) ?: '');
            if ($roleName !== '' && !in_array($roleName, $applicationRoleNames, true)) {
                $applicationRoleNames[] = $roleName;
            }
        }
        return $applicationRoleNames;
    }

    /**
     * Whether this process's stage may run the store on the application's credentials: a stage named in
     * `controlStore.sharedCredentialsStages` (default {@see DEFAULT_SHARED_CREDENTIALS_STAGES}), exactly or as
     * `<name>-…`; never without a stage, never a stage starting with `prod`.
     */
    public function isSharedCredentialsStage(): bool
    {
        $stage = Config::getStage();
        if ($stage === null || str_starts_with(strtolower($stage), 'prod')) {
            return false;
        }
        $sharedCredentialsStages = DriveServerSettings::get('settings.controlStore.sharedCredentialsStages');
        foreach (is_array($sharedCredentialsStages) ? $sharedCredentialsStages : self::DEFAULT_SHARED_CREDENTIALS_STAGES as $sharedCredentialsStage) {
            if (is_string($sharedCredentialsStage) && $sharedCredentialsStage !== '' && ($stage === $sharedCredentialsStage || str_starts_with($stage, $sharedCredentialsStage . '-'))) {
                return true;
            }
        }
        return false;
    }

    protected function logSharedCredentialsWarning(): void
    {
        if ($this->isSharedCredentialsWarningLogged) {
            return;
        }
        $this->isSharedCredentialsWarningLogged = true;
        $warning = 'The control store of the job queue runs on the application\'s database credentials (stage ' . (string)Config::getStage()
            . '): a holder of them can rewrite the replay ledger. Never in production: set ' . self::ENV_PREFIX . 'USER / ' . self::ENV_PREFIX . 'PASSWORD.';
        error_log($warning);
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(DriveQueueControlException::withMessage($warning), LogLevel::WARNING, ['schema' => $this->getSchemaName()], false, IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER);
        } catch (Throwable) {
        }
    }

    /** Whether the store has the fetch admissions (multi-tenant; a single-tenant store may predate them) */
    protected function hasTenantAdmissionsTable(): bool
    {
        return (bool)$this->getConnection()->fetchOne('SELECT pg_catalog.to_regclass(?) IS NOT NULL', ['"' . $this->getSchemaName() . '".tenant_admissions']);
    }

    /** @return string[] the tables the store needs in this mode (multi-tenant: also {@see MULTI_TENANT_TABLE_NAMES}) */
    public function getRequiredTableNames(): array
    {
        return DriveTenantContextService::instance()->isMultiTenantMode() ? [...self::TABLE_NAMES, ...self::MULTI_TENANT_TABLE_NAMES] : self::TABLE_NAMES;
    }

    /** Forgets the availability memo (tests, after a schema apply) */
    public function forgetAvailability(): void
    {
        $this->isAvailableMemo = null;
        $this->availabilityCheckedAt = 0;
    }

    /**
     * Claims a lease of a consumer for one fetch, **in memory only**: nothing is written until a fetched row is attached
     * ({@see attachMessageToLease()} inserts the lease with its message in the transaction that checks the ledger), so
     * an empty poll writes nothing to the store. Null while the control store is not available (fail closed: the caller
     * fetches nothing).
     */
    public function claimLease(string $consumerId, string $queueName, int $deadlineSeconds): ?DriveQueueLease
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $now = time();
        $driveQueueLease = DriveQueueLease::create(DriveMessageIdentityStamp::generateUuid(), $consumerId, $queueName, $now, $now + $deadlineSeconds);
        $driveQueueLease->tenantId = $this->resolveTenantId(DriveQueueLease::DEFAULT_TENANT_ID);
        return $driveQueueLease;
    }

    /**
     * Attaches the fetched row to the lease: the lease row is inserted here, with the row's id, uuid and origin and the
     * handler's deadline, in the transaction that holds the uuid's lock and checks the ledger (a lease exists in the
     * store only for a fetched message). One of the ATTACH_RESULT_* constants. A uuid in the ledger is REPLAYED (no lease
     * is written). When another open lease holds the same uuid (the unique index on
     * live leases): a lease of **this very row** (`message_id`) whose deadline has passed belonged to a consumer that
     * died with it (the row came back after `redeliver_timeout`; a new pod has another consumer id, so only the reaper
     * would close it): it is reaped here as DIED (a death of the job) and the row attached. A lease still within its
     * deadline, one whose consumer still has a fresh heartbeat, or one of another row, keeps the uuid: the row is left
     * unhandled, never refused. A taken-over lease is closed before the new one is written: the old worker's writes,
     * sends and ack are fenced from then on ({@see isLeaseLive()}, {@see closeLease()}).
     *
     * Multi-tenant: `$admissionId` is the fetch admission the row was fetched under. It is turned into the lease in the
     * same transaction (deleted while the lease is inserted, so every other admission counts the tenant's slot once,
     * as an admission before, as a lease after). An admission that expired or was removed meanwhile (its deadline
     * passed: another consumer may already hold the slot) is {@see ATTACH_RESULT_ADMISSION_EXPIRED}, nothing written.
     */
    public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, string $originUuid, int $handleDeadlineSeconds, bool $mayReapExpiredLease = true, ?string $admissionId = null): string
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            // admission and completion of one uuid are serialised: a copy checked while the original was being handled
            // sees the original's ledger entry here, after the lock, never a gap between its check and its attach
            $this->lockMessageUuid($messageUuid, $driveQueueLease->tenantId);
            if ($this->isReplayed($messageUuid, $driveQueueLease->tenantId)) {
                $connection->commit();
                return self::ATTACH_RESULT_REPLAYED;
            }
            if ($admissionId !== null && $admissionId !== '' && $connection->fetchOne(
                $this->qualify('DELETE FROM %s.tenant_admissions WHERE admission_id = ? AND tenant_id = ? AND deadline >= pg_catalog.now() RETURNING admission_id'),
                [$admissionId, $driveQueueLease->tenantId]
            ) === false) {
                $connection->rollBack();
                return self::ATTACH_RESULT_ADMISSION_EXPIRED;
            }
            $admittedAt = time();
            $this->executeControlStatement(
                'INSERT INTO %s.leases (lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, admitted_at, deadline)
                    VALUES (?, ?, ?, ?, ?, ?, ?, pg_catalog.to_timestamp(?), pg_catalog.to_timestamp(?))',
                [$driveQueueLease->leaseId, $driveQueueLease->consumerId, $driveQueueLease->tenantId, $driveQueueLease->queueName,
                    $messageId, $messageUuid, $originUuid, $admittedAt, $admittedAt + $handleDeadlineSeconds]
            );
            $connection->commit();
        } catch (UniqueConstraintViolationException) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $expiredLeaseId = $mayReapExpiredLease ? $this->findExpiredLeaseOfRow($messageUuid, $messageId, $driveQueueLease->tenantId) : null;
            if ($expiredLeaseId === null) {
                return self::ATTACH_RESULT_HELD_BY_LIVE_LEASE;
            }
            $this->recordDeathOfLease($expiredLeaseId);
            return $this->attachMessageToLease($driveQueueLease, $messageId, $messageUuid, $originUuid, $handleDeadlineSeconds, false, $admissionId);
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        $driveQueueLease->messageId = $messageId;
        $driveQueueLease->messageUuid = $messageUuid;
        $driveQueueLease->originUuid = $originUuid;
        $driveQueueLease->admittedAt = $admittedAt;
        $driveQueueLease->deadline = $admittedAt + $handleDeadlineSeconds;
        return self::ATTACH_RESULT_ATTACHED;
    }

    /**
     * The open lease holding a uuid for this very row whose deadline has passed and whose consumer has no fresh
     * heartbeat (its supervisor is gone or never ran: a supervisor that still beats kills its child at the deadline,
     * and its next child records the death itself); null when there is none. The takeover proves no process end: the
     * old worker may still run, which the fencing of its writes, sends and ack catches ({@see isLeaseLive()}).
     */
    protected function findExpiredLeaseOfRow(string $messageUuid, string $messageId, string $tenantId): ?string
    {
        $leaseId = $this->getConnection()->fetchOne(
            $this->qualify('SELECT lease.lease_id FROM %s.leases lease
                LEFT JOIN %s.heartbeats heartbeat ON heartbeat.consumer_id = lease.consumer_id
                WHERE lease.tenant_id = ? AND lease.message_uuid = ? AND lease.message_id = ? AND lease.closed_at IS NULL AND lease.deadline < pg_catalog.now()
                  AND (heartbeat.beat_at IS NULL OR heartbeat.beat_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?))'),
            [$tenantId, $messageUuid, $messageId, DriveQueueSettings::fromConfig()->heartbeatStaleSeconds]
        );
        return $leaseId === false ? null : (string)$leaseId;
    }

    /**
     * Closes a live lease. `$messageUuid` names the handled message of an ack or reject: then the outcome must be
     * recorded (an unavailable store throws, the row stays), and only while the lease is still live (**fencing**: a
     * lease taken over or reaped meanwhile throws {@see DriveQueueLeaseLostException} in the same transaction as the
     * ledger write, so a stale worker's ack writes no ledger entry and deletes no row). Only an ack writes the uuid into the replay ledger (a
     * copy is refused as REPLAYED from then on) and uses up its failure's age exemption; a reject writes no ledger
     * entry: a failed job keeps its uuid in `drive_failed` and may run once more (docs/operations.md › Failed jobs).
     */
    public function closeLease(string $leaseId, string $outcome, ?string $messageUuid = null): void
    {
        if (!$this->isAvailable()) {
            if ($messageUuid !== null) {
                // an ack or reject must never delete its row without its outcome
                throw DriveQueueControlException::withMessage('The control store is not available: the ' . $outcome . ' outcome of ' . $messageUuid . ' cannot be recorded');
            }
            return;
        }
        $isWritingLedger = $messageUuid !== null && $outcome === DriveQueueLease::OUTCOME_ACKED;
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            if ($isWritingLedger) {
                $this->lockMessageUuid($messageUuid);
            }
            $closedLeaseCount = $this->executeControlStatement('UPDATE %s.leases SET closed_at = pg_catalog.now(), outcome = ? WHERE lease_id = ? AND closed_at IS NULL', [$outcome, $leaseId]);
            if ($messageUuid !== null && $closedLeaseCount !== 1) {
                // fencing: an ack or reject of a lease that is no longer live (taken over after its deadline, reaped)
                // records nothing, and the caller deletes no row (the row is the live holder's now)
                throw DriveQueueLeaseLostException::forLease($leaseId, 'the ' . $outcome . ' of ' . $messageUuid);
            }
            if ($isWritingLedger) {
                $this->recordInReplayLedger($messageUuid, $outcome);
                $this->executeControlStatement('UPDATE %s.failures SET completed_at = pg_catalog.now() WHERE tenant_id = ? AND failed_uuid = ? AND completed_at IS NULL', [$this->resolveTenantId(DriveQueueLease::DEFAULT_TENANT_ID), $messageUuid]);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * Closes a lease that may or may not have been written (an attach whose commit answer was lost); a no-op when it
     * was not, or is closed already.
     *
     * @throws DriveQueueControlException the store is not available (the lease stays remembered)
     */
    public function closeLeaseIfWritten(string $leaseId, string $outcome): void
    {
        $this->requireAvailable('closing the possibly written lease ' . $leaseId);
        $this->executeControlStatement('UPDATE %s.leases SET closed_at = pg_catalog.now(), outcome = ? WHERE lease_id = ? AND closed_at IS NULL', [$outcome, $leaseId]);
    }

    /**
     * Whether a lease is still the live one of its message (open: not closed by an ack, a reject, a takeover after its
     * deadline or the reaper). The lease id is the fencing token: each admission writes a new one, at most one lease
     * per message uuid is open (the unique index `leases_live_message`), and a closed lease never opens again, so a
     * running job whose lease is not live has been superseded.
     *
     * @throws DriveQueueControlException the store is not available (never answered as "live")
     */
    public function isLeaseLive(string $leaseId): bool
    {
        $this->requireAvailable('the lease ' . $leaseId);
        return (bool)$this->getConnection()->fetchOne(
            $this->qualify('SELECT EXISTS (SELECT 1 FROM %s.leases WHERE lease_id = ? AND closed_at IS NULL)'),
            [$leaseId]
        );
    }

    /** A transaction lock per message uuid (attach and close of one uuid never interleave) */
    protected function lockMessageUuid(string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->getConnection()->fetchOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', ['clouddrive-queue-message:' . $tenantId . ':' . $messageUuid]);
    }

    /** Writes a uuid into the replay ledger: it completed and any copy of it is refused as REPLAYED */
    public function recordInReplayLedger(string $messageUuid, string $outcome, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->executeControlStatement(
            'INSERT INTO %s.replay_ledger (tenant_id, message_uuid, outcome, recorded_at) VALUES (?, ?, ?, pg_catalog.now()) ON CONFLICT DO NOTHING',
            [$tenantId, $messageUuid, $outcome]
        );
    }

    /**
     * @throws DriveQueueControlException the store is not available (never answered as "not replayed")
     */
    public function isReplayed(string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): bool
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->requireAvailable('the replay of ' . $messageUuid);
        return (bool)$this->getConnection()->fetchOne(
            $this->qualify('SELECT EXISTS (SELECT 1 FROM %s.replay_ledger WHERE tenant_id = ? AND message_uuid = ?)'),
            [$tenantId, $messageUuid]
        );
    }

    /**
     * Whether a row is the very row a lease completed (same row id, same uuid, its uuid in the ledger): its consumer
     * recorded the outcome and died before it deleted the row. Such a row is deleted, not refused.
     *
     * @throws DriveQueueControlException the store is not available
     */
    public function isRowOfCompletedLease(string $messageId, string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): bool
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->requireAvailable('the completion of ' . $messageUuid);
        return (bool)$this->getConnection()->fetchOne(
            $this->qualify('SELECT EXISTS (SELECT 1 FROM %s.leases lease JOIN %s.replay_ledger ledger ON ledger.tenant_id = lease.tenant_id AND ledger.message_uuid = lease.message_uuid
                WHERE lease.tenant_id = ? AND lease.message_id = ? AND lease.message_uuid = ? AND ledger.outcome = ?)'),
            [$tenantId, $messageId, $messageUuid, DriveQueueLease::OUTCOME_ACKED]
        );
    }

    /**
     * Applies one terminal event of a supervisor (idempotent by its uuid): the kill record, and for a kill in ACK the
     * lease closed ACK_KILLED (no death of the job). One transaction.
     */
    public function applyControlEvent(DriveQueueControlEvent $driveQueueControlEvent): void
    {
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: the control event ' . $driveQueueControlEvent->eventUuid . ' stays pending');
        }
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $insertedKillCount = $this->executeControlStatement(
                // the tenant of a kill is the tenant of its lease (the supervisor serves no tenant)
                // (or of its fetch admission: a kill in FETCH while one tenant was asked)
                'INSERT INTO %s.kills (event_id, consumer_id, tenant_id, queue, phase, lease_id, reason, killed_at) VALUES (?, ?, COALESCE((SELECT lease.tenant_id FROM %s.leases lease WHERE lease.lease_id = CAST(? AS uuid)), ' . ($this->hasTenantAdmissionsTable() ? '(SELECT admission.tenant_id FROM %s.tenant_admissions admission WHERE admission.admission_id = CAST(? AS uuid))' : 'CAST(? AS text)') . ', ?), ?, ?, ?, ?, pg_catalog.to_timestamp(?)) ON CONFLICT (event_id) DO NOTHING',
                [$driveQueueControlEvent->eventUuid, $driveQueueControlEvent->consumerId, $driveQueueControlEvent->leaseId, $this->hasTenantAdmissionsTable() ? $driveQueueControlEvent->leaseId : null, DriveQueueLease::DEFAULT_TENANT_ID, $driveQueueControlEvent->queueName, $driveQueueControlEvent->phase, $driveQueueControlEvent->leaseId, $driveQueueControlEvent->phase . ' deadline passed', $driveQueueControlEvent->occurredAt]
            );
            if ($driveQueueControlEvent->phase === DriveQueueConsumerService::PHASE_FETCH && $driveQueueControlEvent->leaseId !== null && $this->hasTenantAdmissionsTable()) {
                // a fetch killed at its deadline, its admission named: the tenant's time (its database stalled) counts
                // once per admission for its breaker, also when the admission already expired; the platform's time
                // (the control store) for no tenant
                $chargedTenantId = $this->endTenantAdmission($driveQueueControlEvent->leaseId, !$driveQueueControlEvent->isPlatformTime);
                if ($chargedTenantId !== null) {
                    // a failure of the tenant: three within the window open its breaker (§3.3.1b)
                    $this->recordTenantBreakerFailure($chargedTenantId, DriveTenantBreakerService::FAILURE_THRESHOLD, DriveTenantBreakerService::FAILURE_WINDOW_SECONDS, DriveTenantBreakerService::FIRST_PROBE_SECONDS, DriveTenantBreakerService::MAX_PROBE_SECONDS);
                }
            }
            if ($driveQueueControlEvent->isAckKill()) {
                $ackKilledTenantId = $this->reconcileAckKillOfLease((string)$driveQueueControlEvent->leaseId);
                // the platform's part of the ack (the outcome on the control store) is no failure of the tenant
                if ($insertedKillCount > 0 && $ackKilledTenantId !== null && !$driveQueueControlEvent->isPlatformTime && $this->hasTenantAdmissionsTable()) {
                    // the ack (the delete in the tenant's database) hung past its deadline: a failure of the tenant's
                    // own database, counted as for a stalled fetch (an event applied twice counts once)
                    $this->recordTenantBreakerFailure($ackKilledTenantId, DriveTenantBreakerService::FAILURE_THRESHOLD, DriveTenantBreakerService::FAILURE_WINDOW_SECONDS, DriveTenantBreakerService::FIRST_PROBE_SECONDS, DriveTenantBreakerService::MAX_PROBE_SECONDS);
                }
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * A kill in ACK is no death of the job (the handler finished; the row, if its delete did not run, comes back after
     * redeliver_timeout and is deleted there when its outcome was recorded, else handled again). The lease is locked:
     * an open one is closed ACK_KILLED; one a successor or the reaper already closed DIED (the event arrived late) is
     * corrected to ACK_KILLED and its job's death count lowered by one. Once ACK_KILLED nothing changes again
     * (idempotent). Runs inside the caller's transaction. Answers the lease's tenant (null without the lease, or for
     * the single-tenant `default`).
     */
    protected function reconcileAckKillOfLease(string $leaseId): ?string
    {
        $leaseRow = $this->getConnection()->fetchAssociative(
            $this->qualify('SELECT tenant_id, queue, origin_uuid, closed_at IS NULL AS is_open, outcome FROM %s.leases WHERE lease_id = ? FOR UPDATE'),
            [$leaseId]
        );
        if ($leaseRow === false) {
            return null;
        }
        $tenantId = (string)$leaseRow['tenant_id'] !== DriveQueueLease::DEFAULT_TENANT_ID ? (string)$leaseRow['tenant_id'] : null;
        if ((bool)$leaseRow['is_open']) {
            $this->executeControlStatement('UPDATE %s.leases SET closed_at = pg_catalog.now(), outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_ACK_KILLED, $leaseId]);
            return $tenantId;
        }
        if ($leaseRow['outcome'] !== DriveQueueLease::OUTCOME_DIED) {
            return $tenantId;
        }
        $this->executeControlStatement('UPDATE %s.leases SET outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_ACK_KILLED, $leaseId]);
        if ($leaseRow['origin_uuid'] !== null) {
            $this->executeControlStatement(
                'UPDATE %s.deaths SET death_count = GREATEST(death_count - 1, 0) WHERE tenant_id = ? AND queue = ? AND origin_uuid = ?',
                [$leaseRow['tenant_id'], $leaseRow['queue'], $leaseRow['origin_uuid']]
            );
        }
        if (DriveTenantContextService::instance()->isMultiTenantMode()) {
            // no death of the tenant's history either (a pause it caused stays: it was decided on what was known)
            $this->executeControlStatement('DELETE FROM %s.tenant_queue_deaths WHERE lease_id = ?', [$leaseId]);
        }
        return $tenantId;
    }

    /**
     * Applies the pending events of a consumer's control event file and removes them from it; true when none is left
     * pending. Never throws: an event that fails stays in the file.
     */
    public function applyControlEventsOfFile(DriveQueueControlEventFile $driveQueueControlEventFile): bool
    {
        $appliedEventUuids = [];
        $isEveryEventApplied = true;
        foreach ($driveQueueControlEventFile->readEvents()->getElements() as $driveQueueControlEvent) {
            try {
                $this->applyControlEvent($driveQueueControlEvent);
                $appliedEventUuids[] = $driveQueueControlEvent->eventUuid;
            } catch (Throwable) {
                $this->resetConnection();
                $isEveryEventApplied = false;
                break;
            }
        }
        if ($appliedEventUuids !== []) {
            $driveQueueControlEventFile->removeAppliedEvents($appliedEventUuids);
        }
        return $isEveryEventApplied;
    }

    /**
     * Forgets the deaths of a job (`app:drive:queue:retry-failed` of a job refused as REPEATED_WORKER_DEATH: an
     * operator's decision after a fix).
     *
     * @throws DriveQueueControlException the control store is not available
     */
    public function forgetDeathsOfJob(string $queueName, string $originUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $tenantId = $this->resolveTenantId($tenantId);
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: the deaths of ' . $originUuid . ' cannot be forgotten');
        }
        $this->executeControlStatement('DELETE FROM %s.deaths WHERE tenant_id = ? AND queue = ? AND origin_uuid = ?', [$tenantId, $queueName, $originUuid]);
    }

    /**
     * Records that the consumer moved a job to `drive_failed` with its identity (idempotent; a job that fails again
     * after a retry gets its entry renewed). Written from the bytes the consumer itself moves, never from a re-read of
     * the queue table. What the entry grants, until the uuid completes ({@see closeLease()}): an exemption from
     * `queue.maxMessageAgeSeconds` for exactly this uuid, and `app:drive:queue:retry-failed` moving the row back
     * ({@see useRetryAuthorization()}; a REPEATED_WORKER_DEATH entry only to a retry naming it, which also forgets the
     * job's deaths). Running is still once only: the replay ledger refuses every copy of a uuid that completed.
     */
    public function recordFailure(DriveQueueFailure $driveQueueFailure, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $tenantId = $this->resolveTenantId($tenantId);
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: the failure of ' . $driveQueueFailure->failedUuid . ' cannot be recorded (the row is never retried)');
        }
        $this->executeControlStatement(
            'INSERT INTO %s.failures (tenant_id, failed_uuid, origin_uuid, queue, reason, retry_scope, recorded_at) VALUES (?, ?, ?, ?, ?, ?, pg_catalog.now())
                ON CONFLICT (tenant_id, failed_uuid) DO UPDATE SET queue = EXCLUDED.queue, reason = EXCLUDED.reason, retry_scope = EXCLUDED.retry_scope,
                    recorded_at = EXCLUDED.recorded_at, retried_at = NULL
                WHERE failures.completed_at IS NULL',
            [$tenantId, $driveQueueFailure->failedUuid, $driveQueueFailure->originUuid, $driveQueueFailure->queueName, $driveQueueFailure->reason, $driveQueueFailure->retryScope]
        );
    }

    /**
     * The recorded failure of a uuid that a retry may move back (`$isNamed`: the retry names the row); null when there
     * is none, the uuid completed since, or its scope needs a named retry.
     */
    public function findRetryableFailure(string $failedUuid, bool $isNamed, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): ?DriveQueueFailure
    {
        $tenantId = $this->resolveTenantId($tenantId);
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: no failed job can be retried');
        }
        $row = $this->getConnection()->fetchAssociative(
            $this->qualify('SELECT failed_uuid, origin_uuid, queue, reason, retry_scope FROM %s.failures
                WHERE tenant_id = ? AND failed_uuid = ? AND completed_at IS NULL AND (retry_scope = ? OR ?)'),
            [$tenantId, $failedUuid, self::RETRY_SCOPE_ANY, $isNamed ? 'true' : 'false']
        );
        return $row === false ? null : DriveQueueFailure::create((string)$row['failed_uuid'], (string)$row['origin_uuid'], (string)$row['queue'], (string)$row['reason'], (string)$row['retry_scope']);
    }

    /**
     * Uses the retry authorization of a uuid (idempotent, nothing is given back; the retry time is set to now, which
     * opens the uuid's age exemption window, {@see hasAgeExemption()}): the failure it authorizes, or null as
     * {@see findRetryableFailure()}. A move that was interrupted or whose commit
     * answer was lost leaves the row retryable or already in its queue; a second copy of the uuid is refused as
     * REPLAYED once the first completes.
     */
    public function useRetryAuthorization(string $failedUuid, bool $isNamed, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): ?DriveQueueFailure
    {
        $tenantId = $this->resolveTenantId($tenantId);
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: no failed job can be retried');
        }
        $row = $this->getConnection()->fetchAssociative(
            $this->qualify('UPDATE %s.failures SET retried_at = pg_catalog.now()
                WHERE tenant_id = ? AND failed_uuid = ? AND completed_at IS NULL AND (retry_scope = ? OR ?)
                RETURNING failed_uuid, origin_uuid, queue, reason, retry_scope'),
            [$tenantId, $failedUuid, self::RETRY_SCOPE_ANY, $isNamed ? 'true' : 'false']
        );
        return $row === false ? null : DriveQueueFailure::create((string)$row['failed_uuid'], (string)$row['origin_uuid'], (string)$row['queue'], (string)$row['reason'], (string)$row['retry_scope']);
    }

    /**
     * Whether a uuid is exempt from `queue.maxMessageAgeSeconds`: a recorded failure of exactly that uuid that a retry
     * put back within the last `$windowSeconds` (`queue.maxMessageAgeSeconds` from the retry) and that has not
     * completed since. A failure never retried grants no exemption; after the window the entry is pruned.
     *
     * @throws DriveQueueControlException the store is not available (never answered as "no exemption" silently)
     */
    public function hasAgeExemption(string $messageUuid, int $windowSeconds, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): bool
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->requireAvailable('the age exemption of ' . $messageUuid);
        return (bool)$this->getConnection()->fetchOne(
            $this->qualify('SELECT EXISTS (SELECT 1 FROM %s.failures WHERE tenant_id = ? AND failed_uuid = ? AND completed_at IS NULL
                AND retried_at IS NOT NULL AND retried_at >= pg_catalog.now() - pg_catalog.make_interval(secs => ?))'),
            [$tenantId, $messageUuid, $windowSeconds]
        );
    }

    /**
     * Discards a failed job for good (`app:drive:queue:discard-failed`): its uuid goes into the ledger as DISCARDED
     * (every copy is refused REPLAYED) and its failure counts as completed (no retry, no exemption). Call it before the
     * row is deleted.
     */
    public function discardFailedJob(string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $tenantId = $this->resolveTenantId($tenantId);
        if (!$this->isAvailable()) {
            throw DriveQueueControlException::withMessage('The control store is not available: ' . $messageUuid . ' cannot be discarded');
        }
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $this->lockMessageUuid($messageUuid, $tenantId);
            $this->recordInReplayLedger($messageUuid, self::LEDGER_OUTCOME_DISCARDED, $tenantId);
            $this->executeControlStatement('UPDATE %s.failures SET completed_at = pg_catalog.now() WHERE tenant_id = ? AND failed_uuid = ? AND completed_at IS NULL', [$tenantId, $messageUuid]);
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * How often the job of `originUuid` took a consumer down
     *
     * @throws DriveQueueControlException the store is not available (never answered as 0)
     */
    public function countDeaths(string $queueName, string $originUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): int
    {
        $tenantId = $this->resolveTenantId($tenantId);
        $this->requireAvailable('the deaths of ' . $originUuid);
        return (int)$this->getConnection()->fetchOne(
            $this->qualify('SELECT death_count FROM %s.deaths WHERE tenant_id = ? AND queue = ? AND origin_uuid = ?'),
            [$tenantId, $queueName, $originUuid]
        );
    }

    /**
     * Records that the consumer holding a live lease died: with a message attached a death of its job (the deaths of
     * its `originUuid` + 1, returned), without one an abandoned lease (no death of any job; null).
     */
    public function recordDeathOfLease(string $leaseId): ?int
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $leaseRow = $connection->fetchAssociative(
                $this->qualify('SELECT tenant_id, queue, origin_uuid FROM %s.leases WHERE lease_id = ? AND closed_at IS NULL FOR UPDATE'),
                [$leaseId]
            );
            if ($leaseRow === false) {
                $connection->commit();
                return null;
            }
            if ($leaseRow['origin_uuid'] === null) {
                $this->executeControlStatement('UPDATE %s.leases SET closed_at = pg_catalog.now(), outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_ABANDONED, $leaseId]);
                $connection->commit();
                return null;
            }
            $this->executeControlStatement('UPDATE %s.leases SET closed_at = pg_catalog.now(), outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_DIED, $leaseId]);
            $deathCount = (int)$connection->fetchOne(
                $this->qualify('INSERT INTO %s.deaths (tenant_id, queue, origin_uuid, death_count, last_death_at) VALUES (?, ?, ?, 1, pg_catalog.now())
                    ON CONFLICT (tenant_id, queue, origin_uuid) DO UPDATE SET death_count = %s.deaths.death_count + 1, last_death_at = pg_catalog.now()
                    RETURNING death_count'),
                [$leaseRow['tenant_id'], $leaseRow['queue'], $leaseRow['origin_uuid']]
            );
            // only a job's first death is evidence against its tenant's queue: a repeat of the same job is one poison item
            // (bounded by queue.maxDeathsPerJob and its handler's own limit, e.g. derivatives.maxProcessDeaths) and
            // never pauses the tenant's whole lane
            if ($deathCount === 1 && DriveTenantContextService::instance()->isMultiTenantMode()) {
                $this->recordTenantQueueDeath((string)$leaseRow['tenant_id'], (string)$leaseRow['queue'], $leaseId);
            }
            $connection->commit();
            return $deathCount;
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * Multi-tenant, inside the death's transaction, for the first death of a job only (a repeat of the same job counts
     * for no tenant, {@see recordDeathOfLease()}): one row of the tenant's death history on the queue, then the
     * queue's quarantine — {@see QUEUE_QUARANTINE_DEATHS} deaths within {@see getQueueQuarantineWindowSeconds()} that
     * came after the tenant's last pause there pause it for {@see QUEUE_QUARANTINE_SECONDS} (`paused_until`, kept in
     * the store, only ever moved later). Deaths that caused a pause never count towards the next one. The insert and
     * the count run under a transaction lock of the tenant's queue: concurrent deaths are counted one after the other,
     * so the death that reaches the threshold always sees the others (none of them is counted by nobody).
     */
    protected function recordTenantQueueDeath(string $tenantId, string $queueName, string $leaseId): void
    {
        $this->getConnection()->fetchOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$this->getSchemaName() . ':queue-deaths:' . $tenantId . ':' . $queueName]);
        $this->executeControlStatement(
            'INSERT INTO %s.tenant_queue_deaths (tenant_id, queue, lease_id, died_at) VALUES (?, ?, ?, pg_catalog.now()) ON CONFLICT (lease_id) DO NOTHING',
            [$tenantId, $queueName, $leaseId]
        );
        $pausedUntil = $this->getConnection()->fetchOne($this->qualify(
            'INSERT INTO %s.tenant_queue_pauses AS pause (queue, tenant_id, paused_at, paused_until)
                SELECT ?, ?, pg_catalog.now(), pg_catalog.now() + pg_catalog.make_interval(secs => ?)
                WHERE (SELECT pg_catalog.count(*) FROM %s.tenant_queue_deaths death
                       WHERE death.tenant_id = ? AND death.queue = ? AND death.died_at >= pg_catalog.now() - pg_catalog.make_interval(secs => ?)
                         AND death.died_at >= COALESCE((SELECT previous.paused_until FROM %s.tenant_queue_pauses previous WHERE previous.queue = ? AND previous.tenant_id = ?), \'-infinity\')) >= ?
             ON CONFLICT (queue, tenant_id) DO UPDATE SET paused_at = EXCLUDED.paused_at, paused_until = GREATEST(pause.paused_until, EXCLUDED.paused_until)
             RETURNING pg_catalog.date_part(\'epoch\', paused_until)::bigint'),
            [$queueName, $tenantId, self::QUEUE_QUARANTINE_SECONDS, $tenantId, $queueName, $this->getQueueQuarantineWindowSeconds($queueName), $queueName, $tenantId, self::QUEUE_QUARANTINE_DEATHS]
        );
        if ($pausedUntil !== false && $pausedUntil !== null) {
            $this->logQuarantine($tenantId, $queueName, (int)$pausedUntil);
        }
    }

    /**
     * Multi-tenant: the tenants paused on `$queueName` now (quarantine, `tenant_queue_pauses`)
     *
     * @return string[]
     * @throws Throwable when the store cannot be read
     */
    public function findPausedTenantIdsOfQueue(string $queueName): array
    {
        return array_map('strval', $this->getConnection()->fetchFirstColumn(
            $this->qualify('SELECT tenant_id FROM %s.tenant_queue_pauses WHERE queue = ? AND paused_until > pg_catalog.now()'),
            [$queueName]
        ));
    }

    /**
     * Lifts a tenant's quarantine on a queue now (`app:drive:tenants:queue-unpause`, an operator's decision after a
     * fix): its pause ends now; only deaths after that count towards the next one, never those that caused it or
     * died while it ran.
     * Answers whether a pause was running.
     */
    /**
     * Counts one more round of an `--all-tenants` command (`maintenance_rounds`) and answers its number (1 for the first):
     * the start of the tenants' order rotates by it, one tenant per round, whenever and however long the rounds run
     *
     * @throws Throwable the store cannot count it
     */
    public function advanceMaintenanceRoundNumber(string $commandName): int
    {
        $row = $this->executeControlStatementReturningRow(
            'INSERT INTO %s.maintenance_rounds (command, round_number) VALUES (?, 1)
             ON CONFLICT (command) DO UPDATE SET round_number = maintenance_rounds.round_number + 1 RETURNING round_number',
            [$commandName]
        );
        return (int)($row['round_number'] ?? 0);
    }

    public function liftTenantQueuePause(string $queueName, string $tenantId): bool
    {
        return $this->executeControlStatement(
            'UPDATE %s.tenant_queue_pauses SET paused_until = pg_catalog.now() WHERE queue = ? AND tenant_id = ? AND paused_until > pg_catalog.now()',
            [$queueName, $tenantId]
        ) > 0;
    }

    /**
     * Logs a quarantine (WARNING, section MESSENGER, context `tenant`, `queue`, `pausedUntil`): the tenant's jobs on the
     * queue died {@see QUEUE_QUARANTINE_DEATHS} times within the queue's window; the platform's text only
     */
    protected function logQuarantine(string $tenantId, string $queueName, int $pausedUntil): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                DriveQueueControlException::withMessage(sprintf('Tenant %s is paused on queue %s until %s: %d job deaths within %d s (quarantine)', $tenantId, $queueName, gmdate('Y-m-d H:i:s', $pausedUntil) . ' UTC', self::QUEUE_QUARANTINE_DEATHS, $this->getQueueQuarantineWindowSeconds($queueName))),
                LogLevel::WARNING,
                ['schema' => $this->getSchemaName(), 'tenant' => $tenantId, 'queue' => $queueName, 'pausedUntil' => $pausedUntil],
                false,
                IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER
            );
        } catch (Throwable) {
        }
    }

    /**
     * The window in which {@see QUEUE_QUARANTINE_DEATHS} deaths of one tenant on `$queueName` pause it:
     * 3 × (the queue's handle deadline + {@see QUEUE_QUARANTINE_DEATH_MARGIN_SECONDS}) + {@see QUEUE_QUARANTINE_WINDOW_EXTRA_SECONDS},
     * so three deaths of the slowest jobs of the queue fit in it
     */
    public function getQueueQuarantineWindowSeconds(string $queueName): int
    {
        return self::QUEUE_QUARANTINE_DEATHS * (DriveQueueSettings::fromConfig()->getHandleDeadlineSeconds($queueName) + self::QUEUE_QUARANTINE_DEATH_MARGIN_SECONDS)
            + self::QUEUE_QUARANTINE_WINDOW_EXTRA_SECONDS;
    }

    /**
     * The live leases of a consumer: at a child's start they are its predecessor's (a death or an abandoned lease).
     */
    public function findLiveLeasesOfConsumer(string $consumerId): DriveQueueLeases
    {
        $driveQueueLeases = new DriveQueueLeases();
        if (!$this->isAvailable()) {
            return $driveQueueLeases;
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            $this->qualify('SELECT lease_id, consumer_id, tenant_id, queue, message_id, message_uuid, origin_uuid, extract(epoch FROM admitted_at)::bigint AS admitted_at, extract(epoch FROM deadline)::bigint AS deadline
                FROM %s.leases WHERE consumer_id = ? AND closed_at IS NULL ORDER BY admitted_at'),
            [$consumerId]
        );
        foreach ($rows as $row) {
            $driveQueueLease = $this->buildLeaseFromRow($row);
            $driveQueueLeases->add($driveQueueLease);
        }
        return $driveQueueLeases;
    }

    /** Records the deaths of the live leases a consumer left (at the start of its next child) */
    public function recordDeathsOfLiveLeasesOfConsumer(string $consumerId): int
    {
        $deathCount = 0;
        foreach ($this->findLiveLeasesOfConsumer($consumerId)->getElements() as $driveQueueLease) {
            if ($this->recordDeathOfLease($driveQueueLease->leaseId) !== null) {
                $deathCount++;
            }
        }
        return $deathCount;
    }

    /**
     * The maintenance's reaper: live leases past their deadline + `$graceSeconds` whose consumer has no fresh
     * heartbeat (its pod is gone) are recorded as deaths (with a message) or abandoned (without).
     */
    public function reapAbandonedLeases(int $graceSeconds, int $heartbeatStaleSeconds): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        $leaseIds = $this->getConnection()->fetchFirstColumn(
            $this->qualify('SELECT lease.lease_id FROM %s.leases lease
                LEFT JOIN %s.heartbeats heartbeat ON heartbeat.consumer_id = lease.consumer_id
                WHERE lease.closed_at IS NULL AND lease.deadline < pg_catalog.now() - pg_catalog.make_interval(secs => ?)
                  AND (heartbeat.beat_at IS NULL OR heartbeat.beat_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?))'),
            [$graceSeconds, $heartbeatStaleSeconds]
        );
        foreach ($leaseIds as $leaseId) {
            $this->recordDeathOfLease((string)$leaseId);
        }
        return count($leaseIds);
    }

    /**
     * Deletes ledger entries, death counters (not those of a quarantined job whose failure is open), closed leases,
     * completed failures, kill records and heartbeats older than `$maxAgeSeconds`, failures a retry put back more than
     * `$retryWindowSeconds` ago that never completed (their age exemption is over), and, last and without failing the
     * run, closed leases without a message whatever their age ({@see pruneClosedLeasesWithoutMessage()}). Leases go in
     * batches of {@see LEASE_PRUNE_BATCH_SIZE}, at most {@see MAX_LEASE_PRUNE_BATCHES} per kind and run (each batch one
     * statement under the statement timeout).
     */
    public function pruneOldRecords(int $maxAgeSeconds, int $retryWindowSeconds): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        $deletedRows = 0;
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.replay_ledger WHERE recorded_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
        // the deaths of a quarantined job stay while its REPEATED_WORKER_DEATH failure is open (a copy put back without
        // --id must still meet its count)
        $deletedRows += $this->executeControlStatement(
            'DELETE FROM %s.deaths death WHERE death.last_death_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)
                AND NOT EXISTS (SELECT 1 FROM %s.failures failure WHERE failure.tenant_id = death.tenant_id AND failure.origin_uuid = death.origin_uuid
                    AND failure.queue = death.queue AND failure.reason = ? AND failure.completed_at IS NULL)',
            [$maxAgeSeconds, DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH]
        );
        $deletedRows += $this->deleteLeasesInBatches(
            'DELETE FROM %s.leases WHERE lease_id IN (SELECT lease_id FROM %s.leases WHERE closed_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?) ORDER BY closed_at LIMIT ?)',
            [$maxAgeSeconds]
        );
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.failures WHERE completed_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
        // a retry whose job did not complete within its exemption window: the entry goes (a copy is too old from then on)
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.failures WHERE completed_at IS NULL AND retried_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$retryWindowSeconds]);
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.kills WHERE killed_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
        if (DriveTenantContextService::instance()->isMultiTenantMode()) {
            // the quarantine's history and its pauses, long past any window and pause
            $deletedRows += $this->executeControlStatement('DELETE FROM %s.tenant_queue_deaths WHERE died_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
            $deletedRows += $this->executeControlStatement('DELETE FROM %s.tenant_queue_pauses WHERE paused_until < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
        }
        // a consumer id of a pod gone long ago (the reaper reads a missing heartbeat as a stale one)
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.heartbeats WHERE beat_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [$maxAgeSeconds]);
        // last, and never failing the run: no index covers it, so on a very large table a batch may reach the statement
        // timeout; every other prune has run by then
        try {
            $deletedRows += $this->pruneClosedLeasesWithoutMessage();
        } catch (Throwable $throwable) {
            $this->resetConnection();
            $this->logPruneFailure('closed leases without a message', $throwable);
        }
        return $deletedRows;
    }

    /**
     * Deletes closed leases that never carried a message, whatever their age: they record nothing a check reads (no
     * death, no ledger, no completed row). From 2.0.1 none is written (a lease is inserted with its message); these
     * are the RELEASED and ABANDONED rows 2.0.0 wrote per poll, so the first maintenance runs after the upgrade empty
     * the backlog. One pass per run in `lease_id` order (keyset over the primary key: each batch continues after the
     * last id the one before deleted, never scanning the emptied part again), batches of {@see LEASE_PRUNE_BATCH_SIZE},
     * at most {@see MAX_LEASE_PRUNE_BATCHES}. A batch that fails throws (its rows stay; {@see pruneOldRecords()} runs
     * this last and catches it).
     */
    public function pruneClosedLeasesWithoutMessage(): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        $deletedRows = 0;
        $afterLeaseId = '00000000-0000-0000-0000-000000000000';
        for ($batchIndex = 0; $batchIndex < static::MAX_LEASE_PRUNE_BATCHES; $batchIndex++) {
            $deletedLeaseIds = $this->getConnection()->fetchFirstColumn(
                $this->qualify('WITH batch AS (SELECT lease_id FROM %s.leases WHERE lease_id > CAST(? AS uuid) AND closed_at IS NOT NULL AND message_uuid IS NULL ORDER BY lease_id LIMIT ?)
                    DELETE FROM %s.leases lease USING batch WHERE lease.lease_id = batch.lease_id RETURNING lease.lease_id'),
                [$afterLeaseId, static::LEASE_PRUNE_BATCH_SIZE]
            );
            $deletedRows += count($deletedLeaseIds);
            if (count($deletedLeaseIds) < static::LEASE_PRUNE_BATCH_SIZE) {
                break;
            }
            // the canonical lower-case text of a uuid sorts like the uuid itself
            $afterLeaseId = max(array_map('strval', $deletedLeaseIds));
        }
        return $deletedRows;
    }

    /**
     * Runs a batch delete of leases (its last parameter the batch size) until a batch deletes less than a full batch or
     * {@see MAX_LEASE_PRUNE_BATCHES} ran; the rows deleted
     *
     * @param list<mixed> $parameters the parameters before the batch size
     */
    protected function deleteLeasesInBatches(string $sqlWithSchemaPlaceholder, array $parameters): int
    {
        $deletedRows = 0;
        for ($batchIndex = 0; $batchIndex < static::MAX_LEASE_PRUNE_BATCHES; $batchIndex++) {
            $deletedBatchRows = $this->executeControlStatement($sqlWithSchemaPlaceholder, [...$parameters, static::LEASE_PRUNE_BATCH_SIZE]);
            $deletedRows += $deletedBatchRows;
            if ($deletedBatchRows < static::LEASE_PRUNE_BATCH_SIZE) {
                break;
            }
        }
        return $deletedRows;
    }

    /** A supervisor's heartbeat (live consumers are those with a fresh one) */
    public function writeHeartbeat(string $consumerId, string $queueName, ?int $childProcessId, string $phase): void
    {
        if (!$this->isAvailable()) {
            return;
        }
        $this->executeControlStatement(
            'INSERT INTO %s.heartbeats (consumer_id, queue, child_pid, phase, beat_at) VALUES (?, ?, ?, ?, pg_catalog.now())
             ON CONFLICT (consumer_id) DO UPDATE SET queue = EXCLUDED.queue, child_pid = EXCLUDED.child_pid, phase = EXCLUDED.phase, beat_at = pg_catalog.now()',
            [$consumerId, $queueName, $childProcessId, $phase]
        );
    }

    /** The number of consumers of a queue with a heartbeat younger than `$freshSeconds` (0 also when the store is unavailable; {@see measureLiveConsumers()} tells the two apart) */
    public function countLiveConsumers(string $queueName, int $freshSeconds): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        return (int)$this->getConnection()->fetchOne(
            $this->qualify('SELECT pg_catalog.count(*) FROM %s.heartbeats WHERE queue = ? AND beat_at >= pg_catalog.now() - pg_catalog.make_interval(secs => ?)'),
            [$queueName, $freshSeconds]
        );
    }

    /**
     * The DDL of the control store: idempotent (`IF NOT EXISTS`), additive.
     *
     * @return string[]
     */
    public function buildSchemaStatements(): array
    {
        return array_map($this->qualify(...), [
            'CREATE SCHEMA IF NOT EXISTS %s',
            'CREATE TABLE IF NOT EXISTS %s.leases (
                lease_id uuid PRIMARY KEY,
                consumer_id text NOT NULL,
                tenant_id text NOT NULL,
                queue text NOT NULL,
                message_id text NULL,
                message_uuid uuid NULL,
                origin_uuid uuid NULL,
                admitted_at timestamptz NOT NULL,
                deadline timestamptz NOT NULL,
                closed_at timestamptz NULL,
                outcome text NULL
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS leases_live_message ON %s.leases (tenant_id, message_uuid) WHERE closed_at IS NULL AND message_uuid IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS leases_live_consumer ON %s.leases (consumer_id) WHERE closed_at IS NULL',
            'CREATE INDEX IF NOT EXISTS leases_closed_at ON %s.leases (closed_at) WHERE closed_at IS NOT NULL',
            'CREATE TABLE IF NOT EXISTS %s.deaths (
                tenant_id text NOT NULL,
                queue text NOT NULL,
                origin_uuid uuid NOT NULL,
                death_count integer NOT NULL,
                last_death_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, queue, origin_uuid)
            )',
            'CREATE TABLE IF NOT EXISTS %s.replay_ledger (
                tenant_id text NOT NULL,
                message_uuid uuid NOT NULL,
                outcome text NOT NULL,
                recorded_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, message_uuid)
            )',
            'CREATE INDEX IF NOT EXISTS replay_ledger_recorded_at ON %s.replay_ledger (recorded_at)',
            'CREATE TABLE IF NOT EXISTS %s.failures (
                tenant_id text NOT NULL,
                failed_uuid uuid NOT NULL,
                origin_uuid uuid NOT NULL,
                queue text NOT NULL,
                reason text NOT NULL,
                retry_scope text NOT NULL,
                recorded_at timestamptz NOT NULL,
                retried_at timestamptz NULL,
                completed_at timestamptz NULL,
                PRIMARY KEY (tenant_id, failed_uuid)
            )',
            'CREATE TABLE IF NOT EXISTS %s.kills (
                kill_id bigserial PRIMARY KEY,
                event_id uuid NULL,
                consumer_id text NOT NULL,
                tenant_id text NOT NULL,
                queue text NOT NULL,
                phase text NOT NULL,
                lease_id uuid NULL,
                reason text NOT NULL,
                killed_at timestamptz NOT NULL
            )',
            'ALTER TABLE %s.kills ADD COLUMN IF NOT EXISTS event_id uuid NULL',
            'CREATE UNIQUE INDEX IF NOT EXISTS kills_event ON %s.kills (event_id)',
            'CREATE TABLE IF NOT EXISTS %s.heartbeats (
                consumer_id text PRIMARY KEY,
                queue text NOT NULL,
                child_pid integer NULL,
                phase text NOT NULL,
                beat_at timestamptz NOT NULL
            )',
            // multi-tenant fairness (3.0): the hint and the last service of each tenant's queue; a store without it
            // selects every tenant in file order
            'CREATE TABLE IF NOT EXISTS %s.tenant_queues (
                queue text NOT NULL,
                tenant_id text NOT NULL,
                hint_seq bigint NOT NULL DEFAULT 0,
                not_before timestamptz NULL,
                last_served_at timestamptz NULL,
                PRIMARY KEY (queue, tenant_id)
            )',
            // multi-tenant (3.0): the server-side identity of each tenant's database, held by exactly one tenant (an
            // alias host name or a pooler in front of another tenant's database is refused at the first build)
            'CREATE TABLE IF NOT EXISTS %s.tenant_databases (
                system_identifier text NOT NULL,
                database_oid bigint NOT NULL,
                tenant_id text NOT NULL,
                claimed_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                PRIMARY KEY (system_identifier, database_oid)
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS tenant_databases_tenant ON %s.tenant_databases (tenant_id)',
            // multi-tenant (3.0): the breaker of each tenant, authoritative for every pod (web pods mirror it shortly)
            'CREATE TABLE IF NOT EXISTS %s.tenant_breakers (
                tenant_id text PRIMARY KEY,
                failure_count integer NOT NULL DEFAULT 0,
                window_started_at timestamptz NULL,
                is_open boolean NOT NULL DEFAULT false,
                probe_due_at timestamptz NULL,
                open_count integer NOT NULL DEFAULT 0,
                changed_at timestamptz NOT NULL DEFAULT pg_catalog.now()
            )',
            // multi-tenant (3.0): the fetch admissions in progress (a consumer asking one tenant), counted as running
            'CREATE TABLE IF NOT EXISTS %s.tenant_admissions (
                admission_id uuid PRIMARY KEY,
                queue text NOT NULL,
                tenant_id text NOT NULL,
                consumer_id text NOT NULL,
                admitted_at timestamptz NOT NULL,
                deadline timestamptz NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS tenant_admissions_queue ON %s.tenant_admissions (queue, tenant_id)',
            // multi-tenant (3.0): every death of a tenant's job per queue (the quarantine's window), one row per lease
            'CREATE TABLE IF NOT EXISTS %s.tenant_queue_deaths (
                lease_id uuid PRIMARY KEY,
                tenant_id text NOT NULL,
                queue text NOT NULL,
                died_at timestamptz NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS tenant_queue_deaths_window ON %s.tenant_queue_deaths (queue, tenant_id, died_at)',
            // multi-tenant (3.0): the quarantine of a tenant's queue, until `paused_until`
            'CREATE TABLE IF NOT EXISTS %s.tenant_queue_pauses (
                queue text NOT NULL,
                tenant_id text NOT NULL,
                paused_at timestamptz NOT NULL,
                paused_until timestamptz NOT NULL,
                PRIMARY KEY (queue, tenant_id)
            )',
            // multi-tenant (3.0): admissions that expired or were killed, one row each, so a kill event counts its
            // admission once for the tenant's breaker whenever it arrives (`charged`), and never a platform kill
            'CREATE TABLE IF NOT EXISTS %s.tenant_admission_ends (
                admission_id uuid PRIMARY KEY,
                tenant_id text NOT NULL,
                queue text NOT NULL,
                ended_at timestamptz NOT NULL,
                charged boolean NOT NULL DEFAULT false
            )',
            'CREATE INDEX IF NOT EXISTS tenant_admission_ends_ended ON %s.tenant_admission_ends (ended_at)',
            // multi-tenant (3.0): failed bookkeeping steps of a tenant's queue (hints), counted for the metrics
            'CREATE TABLE IF NOT EXISTS %s.tenant_bookkeeping_failures (
                tenant_id text NOT NULL,
                operation text NOT NULL,
                failure_count bigint NOT NULL,
                last_failed_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, operation)
            )',
            // multi-tenant (3.0): the rounds of an `--all-tenants` command so far (the start of its tenants' order)
            'CREATE TABLE IF NOT EXISTS %s.maintenance_rounds (
                command text PRIMARY KEY,
                round_number bigint NOT NULL
            )',
            // the store is its own role's: nothing through PUBLIC (the trust check refuses any other writer)
            'REVOKE ALL ON SCHEMA %s FROM PUBLIC',
            'REVOKE ALL ON ALL TABLES IN SCHEMA %s FROM PUBLIC',
            'REVOKE ALL ON ALL SEQUENCES IN SCHEMA %s FROM PUBLIC',
        ]);
    }

    /**
     * Creates the schema and tables (`app:drive:schema:apply`), in one transaction.
     *
     * @return string[] the statements run
     */
    public function applySchema(): array
    {
        $statements = $this->buildSchemaStatements();
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($statements as $statement) {
                $connection->executeStatement($statement);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        $this->forgetAvailability();
        return $statements;
    }

    /** `controlStore.schema` of the settings, default {@see DEFAULT_SCHEMA}; letters, digits and `_` only */
    public function getSchemaName(): string
    {
        $schemaName = DriveServerSettings::get('settings.controlStore.schema');
        return is_string($schemaName) && preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $schemaName) === 1 ? $schemaName : self::DEFAULT_SCHEMA;
    }

    /** Whether the control store has a role of its own (`PLATFORM_DB_DRIVE_CONTROL_USER`, {@see ENV_PREFIX}) */
    public function hasOwnCredentials(): bool
    {
        return (string)(Config::getEnv(self::ENV_PREFIX . 'USER') ?: '') !== '';
    }

    /** The control store's own connection (never a Core scope, never the active one) */
    public function getConnection(): Connection
    {
        if ($this->controlStoreConnection !== null) {
            return $this->controlStoreConnection;
        }
        $credentialsPrefix = $this->hasOwnCredentials() ? self::ENV_PREFIX : 'PLATFORM_DB_DEFAULT_';
        $host = (string)(Config::getEnv(self::ENV_PREFIX . 'HOST') ?: Config::getEnv('PLATFORM_DB_DEFAULT_DIRECT_HOST') ?: Config::getEnv('PLATFORM_DB_DEFAULT_HOST') ?: '');
        $port = (string)(Config::getEnv(self::ENV_PREFIX . 'PORT') ?: Config::getEnv('PLATFORM_DB_DEFAULT_DIRECT_PORT') ?: Config::getEnv('PLATFORM_DB_DEFAULT_PORT') ?: '5432');
        $controlStoreConnection = DriverManager::getConnection([
            'driverClass' => PdoPgSqlDriver::class,
            'host' => $host,
            'port' => (int)$port,
            'dbname' => (string)(Config::getEnv(self::ENV_PREFIX . 'DATABASE') ?: Config::getEnv('PLATFORM_DB_DEFAULT_DATABASE') ?: ''),
            'user' => (string)(Config::getEnv($credentialsPrefix . 'USER') ?: ''),
            'password' => (string)(Config::getEnv($credentialsPrefix . 'PASSWORD') ?: ''),
            'application_name' => 'clouddrive-control-store',
            // no session state: every statement in a transaction that sets search path and timeout for itself only
            'wrapperClass' => DriveControlStoreConnection::class,
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => self::CONNECT_TIMEOUT_SECONDS,
            PdoPgSqlDriver::PARAM_TCP_USER_TIMEOUT_MILLISECONDS => self::STATEMENT_TIMEOUT_MILLISECONDS,
        ]);
        // the trusted search path (no function, operator or type of a schema another role can create in ever runs as
        // the control role; the control SQL also names every built-in as pg_catalog.* and every table with its
        // schema) and the statement timeout (a statement waiting on a lock or a stalled backend ends) are set per
        // transaction by DriveControlStoreConnection, never for the session: a transaction pooler would hand a session
        // setting to the application's connections of the same pool
        $this->controlStoreConnection = $controlStoreConnection;
        return $this->controlStoreConnection;
    }

    /** Closes the connection (after a failure; the next use opens a new one) */
    public function resetConnection(): void
    {
        try {
            $this->controlStoreConnection?->close();
        } catch (Throwable) {
        }
        $this->controlStoreConnection = null;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function buildLeaseFromRow(array $row): DriveQueueLease
    {
        $driveQueueLease = DriveQueueLease::create((string)$row['lease_id'], (string)$row['consumer_id'], (string)$row['queue'], (int)$row['admitted_at'], (int)$row['deadline']);
        $driveQueueLease->tenantId = (string)$row['tenant_id'];
        $driveQueueLease->messageId = $row['message_id'] !== null ? (string)$row['message_id'] : null;
        $driveQueueLease->messageUuid = $row['message_uuid'] !== null ? (string)$row['message_uuid'] : null;
        $driveQueueLease->originUuid = $row['origin_uuid'] !== null ? (string)$row['origin_uuid'] : null;
        return $driveQueueLease;
    }

    /**
     * @param list<mixed> $parameters
     */
    protected function executeControlStatement(string $sqlWithSchemaPlaceholder, array $parameters): int
    {
        return (int)$this->getConnection()->executeStatement($this->qualify($sqlWithSchemaPlaceholder), $parameters);
    }

    /** Puts the quoted schema name for every `%s` of a statement */
    protected function qualify(string $sqlWithSchemaPlaceholder): string
    {
        return str_replace('%s', '"' . $this->getSchemaName() . '"', $sqlWithSchemaPlaceholder);
    }

    /** Logs a prune that failed (a WARNING in the issues log; the maintenance goes on) */
    protected function logPruneFailure(string $what, Throwable $throwable): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                DriveQueueControlException::withMessage('The control store prune of ' . $what . ' failed; it is tried again at the next maintenance run (' . $throwable::class . ': ' . $throwable->getMessage() . ')'),
                LogLevel::WARNING,
                ['schema' => $this->getSchemaName()],
                false,
                IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER
            );
        } catch (Throwable) {
        }
    }

    /**
     * Logs that the store is not available: an ERROR in the issues log ({@see DriveControlStoreUnavailableException},
     * section MESSENGER, context `schema` and `reasonCode`), at most every {@see UNAVAILABLE_LOG_INTERVAL_SECONDS} per
     * process for one reason; a reason other than the last one logged is logged at once.
     */
    protected function logUnavailable(string $reasonCode, string $detail): void
    {
        $this->unavailableReasonCode = $reasonCode;
        $this->unavailableReasonDetail = $detail;
        if ($this->isUnavailableLogSuppressed) {
            return;
        }
        if ($reasonCode === $this->unavailableLoggedReasonCode && time() - $this->unavailableLoggedAt < self::UNAVAILABLE_LOG_INTERVAL_SECONDS) {
            return;
        }
        $this->unavailableLoggedAt = time();
        $this->unavailableLoggedReasonCode = $reasonCode;
        $this->writeUnavailableIssue(DriveControlStoreUnavailableException::withReason($reasonCode, $detail));
    }

    /** Writes the unavailable store's issue (ERROR, section MESSENGER, context `schema`, `reasonCode`); never throws */
    protected function writeUnavailableIssue(DriveControlStoreUnavailableException $driveControlStoreUnavailableException): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                $driveControlStoreUnavailableException,
                LogLevel::ERROR,
                ['schema' => $this->getSchemaName(), 'reasonCode' => $driveControlStoreUnavailableException->reasonCode],
                false,
                IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER
            );
        } catch (Throwable) {
        }
    }

    /**
     * The tenant of a control-store row: the given one, or for the default (`default`) in multi-tenant mode the active
     * tenant — fail closed without one. Single-tenant every row stays `default` (the 2.x rows).
     */
    protected function resolveTenantId(string $tenantId): string
    {
        if ($tenantId !== DriveQueueLease::DEFAULT_TENANT_ID) {
            return $tenantId;
        }
        $driveTenantContextService = DriveTenantContextService::instance();
        return $driveTenantContextService->isMultiTenantMode() ? $driveTenantContextService->requireActiveTenant()->id : $tenantId;
    }

    /**
     * Multi-tenant: a row was written to `$queueName` of the active tenant, due at `$availableAt` — its hint is raised
     * and its earliest due time lowered, so the consumers ask that tenant again.
     */
    public function noteTenantQueueWork(string $queueName, int $availableAt, ?string $tenantId = null): void
    {
        $this->executeControlStatement(
            'INSERT INTO %s.tenant_queues AS state (queue, tenant_id, hint_seq, not_before) VALUES (?, ?, 1, pg_catalog.to_timestamp(?))
             ON CONFLICT (queue, tenant_id) DO UPDATE SET hint_seq = state.hint_seq + 1,
                not_before = LEAST(COALESCE(state.not_before, EXCLUDED.not_before), EXCLUDED.not_before)',
            [$queueName, $tenantId ?? $this->resolveTenantId(DriveQueueLease::DEFAULT_TENANT_ID), $availableAt]
        );
    }

    /**
     * Multi-tenant: a fetch of `$tenantId` (named, the fetch has left the tenant by now) found no due row — its hint
     * goes down to the next row's time (none: no hint) unless a send raised it meanwhile (`$seenHintSequence` is no
     * longer the store's).
     */
    public function noteTenantQueueEmpty(string $queueName, string $tenantId, int $seenHintSequence, ?int $nextAvailableAt): void
    {
        $this->executeControlStatement(
            'INSERT INTO %s.tenant_queues AS state (queue, tenant_id, hint_seq, not_before) VALUES (?, ?, 0, CAST(? AS timestamptz))
             ON CONFLICT (queue, tenant_id) DO UPDATE SET not_before = EXCLUDED.not_before WHERE state.hint_seq = ?',
            [$queueName, $tenantId, $nextAvailableAt === null ? 'infinity' : gmdate('Y-m-d H:i:sP', $nextAvailableAt), $seenHintSequence]
        );
    }

    /**
     * Multi-tenant: counts a failed bookkeeping step of a tenant's queue (a hint not written; `$operation` e.g.
     * {@see BOOKKEEPING_HINT_EMPTY}), exported as `drive_tenant_bookkeeping_failures_total`; a store that cannot take the
     * count leaves it to the log line the caller writes. Never throws.
     */
    public function recordBookkeepingFailure(string $tenantId, string $operation): void
    {
        try {
            $this->executeControlStatement(
                'INSERT INTO %s.tenant_bookkeeping_failures AS failure (tenant_id, operation, failure_count, last_failed_at) VALUES (?, ?, 1, pg_catalog.now())
                 ON CONFLICT (tenant_id, operation) DO UPDATE SET failure_count = LEAST(failure.failure_count + 1, 9000000000000000000), last_failed_at = pg_catalog.now()',
                [$tenantId, $operation]
            );
        } catch (Throwable) {
        }
    }

    /**
     * Multi-tenant: the failed bookkeeping steps per tenant and operation (`drive_tenant_bookkeeping_failures_total`)
     *
     * @throws Throwable when the store cannot be read
     */
    public function findBookkeepingFailureCounts(): DriveTenantBookkeepingFailureCounts
    {
        $driveTenantBookkeepingFailureCounts = new DriveTenantBookkeepingFailureCounts();
        foreach ($this->getConnection()->fetchAllAssociative($this->qualify('SELECT tenant_id, operation, failure_count FROM %s.tenant_bookkeeping_failures ORDER BY tenant_id, operation')) as $row) {
            $driveTenantBookkeepingFailureCounts->add(new DriveTenantBookkeepingFailureCount((string)$row['tenant_id'], (string)$row['operation'], (int)$row['failure_count']));
        }
        return $driveTenantBookkeepingFailureCounts;
    }

    /**
     * Multi-tenant: the queue state of every tenant of `$queueName` (hints, last service, running jobs and fetches in
     * progress). Throws when the store cannot be read: nothing is admitted on states nobody can read.
     */
    public function findTenantQueueStates(string $queueName): DriveTenantQueueStates
    {
        $driveTenantQueueStates = new DriveTenantQueueStates();
        $rows = $this->getConnection()->fetchAllAssociative(
            $this->qualify('SELECT tenants.tenant_id, COALESCE(state.hint_seq, 0) AS hint_seq, state.tenant_id IS NOT NULL AS has_hint,
                    CASE WHEN state.not_before = \'infinity\' THEN 9223372036 ELSE pg_catalog.date_part(\'epoch\', state.not_before)::bigint END AS not_before,
                    COALESCE(pg_catalog.date_part(\'epoch\', state.last_served_at)::bigint, 0) AS last_served_at,
                    COALESCE(running.running_count, 0) AS running_count
             FROM (SELECT tenant_id FROM %s.tenant_queues WHERE queue = ? UNION SELECT tenant_id FROM %s.leases WHERE queue = ? AND closed_at IS NULL
                   UNION SELECT tenant_id FROM %s.tenant_admissions WHERE queue = ?) tenants
             LEFT JOIN %s.tenant_queues state ON state.queue = ? AND state.tenant_id = tenants.tenant_id
             LEFT JOIN (SELECT tenant_id, pg_catalog.count(*) AS running_count FROM (
                    SELECT tenant_id FROM %s.leases WHERE queue = ? AND closed_at IS NULL AND message_id IS NOT NULL
                    UNION ALL SELECT tenant_id FROM %s.tenant_admissions WHERE queue = ?) live GROUP BY tenant_id) running
                ON running.tenant_id = tenants.tenant_id'),
            [$queueName, $queueName, $queueName, $queueName, $queueName, $queueName]
        );
        foreach ($rows as $row) {
            $driveTenantQueueStates->add(new DriveTenantQueueState(
                (string)$row['tenant_id'],
                (int)$row['hint_seq'],
                $row['not_before'] === null ? null : (int)$row['not_before'],
                (int)$row['last_served_at'],
                (int)$row['running_count'],
                (bool)$row['has_hint']
            ));
        }
        return $driveTenantQueueStates;
    }

    /**
     * Multi-tenant: admits this consumer to fetch from one tenant's `$queueName`, atomically for every consumer of the
     * queue (one transaction under the queue's advisory lock): fetch admissions whose deadline passed are moved to
     * `tenant_admission_ends`, charged to nobody here (a kill event or the consumer's close counts a stall once,
     * {@see endTenantAdmission()}); their tenants go to the back; then the tenant is chosen
     * from the states as they are now — running jobs and fetches in progress, open breakers, quarantined queues (at
     * least {@see QUEUE_QUARANTINE_DEATHS} job deaths within the queue's window paused it, {@see recordTenantQueueDeath()}), the live consumers by
     * their heartbeats — and its admission is written before the lock is released, so the next consumer counts it.
     * Null when no tenant may be asked. Throws when the store cannot be read or written: nothing is fetched.
     *
     * @param string[] $excludedTenantIds tenants this consumer already asked in this poll
     */
    public function admitTenantFetch(DriveTenantRegistry $driveTenantRegistry, string $queueName, string $consumerId, int $fetchDeadlineSeconds, int $heartbeatFreshSeconds, array $excludedTenantIds = []): ?DriveTenantAdmission
    {
        $this->requireAvailable('the admission of a fetch from ' . $queueName);
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $connection->fetchOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtext(?))', [$this->getSchemaName() . ':admission:' . $queueName]);
            // expired admissions end, each kept on its own: whose time ran out (the tenant's database or the control
            // store) only the supervisor's kill event of that fetch knows — it charges the tenant once per admission,
            // before or after this ({@see endTenantAdmission()}); an expiry alone charges nobody
            $expiredAdmissionRows = $connection->fetchAllAssociative(
                $this->qualify('WITH expired AS (DELETE FROM %s.tenant_admissions WHERE queue = ? AND deadline < pg_catalog.now() RETURNING admission_id, tenant_id, queue)
                    INSERT INTO %s.tenant_admission_ends (admission_id, tenant_id, queue, ended_at) SELECT admission_id, tenant_id, queue, pg_catalog.now() FROM expired
                    ON CONFLICT (admission_id) DO NOTHING RETURNING tenant_id'),
                [$queueName]
            );
            $stalledTenantIds = array_values(array_unique(array_map(static fn (array $expiredAdmissionRow): string => (string)$expiredAdmissionRow['tenant_id'], $expiredAdmissionRows)));
            foreach ($stalledTenantIds as $stalledTenantId) {
                $this->noteTenantQueueServedOf($queueName, $stalledTenantId);
            }
            $this->executeControlStatement('DELETE FROM %s.tenant_admission_ends WHERE ended_at < pg_catalog.now() - pg_catalog.make_interval(secs => ?)', [self::ADMISSION_END_RETENTION_SECONDS]);
            $driveTenantQueueStates = $this->findTenantQueueStates($queueName);
            $notAskedTenantIds = array_values(array_unique(array_merge(
                $excludedTenantIds,
                $stalledTenantIds,
                array_map('strval', $connection->fetchFirstColumn($this->qualify('SELECT tenant_id FROM %s.tenant_breakers WHERE is_open'))),
                $this->findPausedTenantIdsOfQueue($queueName)
            )));
            // measured, never the configured number: the other consumers with a fresh heartbeat, plus this one (it is
            // asking); no heartbeat at all leaves one consumer, so only reserved work is admitted beyond it
            $liveConsumerCount = $this->measureLiveConsumers($queueName, $heartbeatFreshSeconds, $consumerId);
            $orderedTenantIds = DriveTenantQueueSelector::orderTenantsToAsk(
                $driveTenantRegistry,
                $driveTenantQueueStates,
                $queueName,
                time(),
                $notAskedTenantIds,
                $liveConsumerCount
            );
            $driveTenantAdmission = null;
            if ($orderedTenantIds !== []) {
                // the deadline on the database's clock, the clock it is compared with (never PHP's time())
                $admissionId = DriveMessageIdentityStamp::generateUuid();
                $deadline = (int)$connection->fetchOne(
                    $this->qualify('INSERT INTO %s.tenant_admissions (admission_id, queue, tenant_id, consumer_id, admitted_at, deadline)
                        VALUES (?, ?, ?, ?, pg_catalog.now(), pg_catalog.now() + pg_catalog.make_interval(secs => ?))
                        RETURNING pg_catalog.date_part(\'epoch\', deadline)::bigint'),
                    [$admissionId, $queueName, $orderedTenantIds[0], $consumerId, $fetchDeadlineSeconds]
                );
                $driveTenantAdmission = new DriveTenantAdmission($admissionId, $orderedTenantIds[0], $queueName, $deadline, $stalledTenantIds, $driveTenantQueueStates->findStateOfTenant($orderedTenantIds[0])->hintSequence);
                // its turn: the next consumers prefer the others, whatever this fetch finds
                $this->noteTenantQueueServedOf($queueName, $driveTenantAdmission->tenantId);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        return $driveTenantAdmission ?? ($stalledTenantIds !== [] ? new DriveTenantAdmission('', '', $queueName, 0, $stalledTenantIds) : null);
    }

    /**
     * The live consumers of `$queueName` as measured: the consumers whose supervisor beat within
     * `$heartbeatFreshSeconds`, plus `$askingConsumerId` when it is not among them (it is running: it asks). Without
     * `$askingConsumerId` only the heartbeats (the metrics). Throws when the store cannot be read (unavailable is no
     * number; the caller admits nothing).
     */
    public function measureLiveConsumers(string $queueName, int $heartbeatFreshSeconds, ?string $askingConsumerId = null): int
    {
        $freshConsumerCount = (int)$this->getConnection()->fetchOne(
            $this->qualify('SELECT pg_catalog.count(*) FROM %s.heartbeats WHERE queue = ? AND beat_at >= pg_catalog.now() - pg_catalog.make_interval(secs => ?) AND consumer_id <> ?'),
            [$queueName, $heartbeatFreshSeconds, (string)$askingConsumerId]
        );
        return $freshConsumerCount + ($askingConsumerId !== null ? 1 : 0);
    }

    /** Multi-tenant: the fetch of an admission ended (found a job, found none, or failed) */
    /**
     * Multi-tenant, inside the caller's transaction: ends an admission (deleted from the open ones, kept in
     * `tenant_admission_ends`) and, with `$isChargedToTenant`, charges it to its tenant once. Answers the tenant to
     * count a failure for — null when the admission is unknown, the time was the platform's or it was charged before.
     */
    protected function endTenantAdmission(string $admissionId, bool $isChargedToTenant): ?string
    {
        $connection = $this->getConnection();
        $openAdmission = $connection->fetchAssociative(
            $this->qualify('DELETE FROM %s.tenant_admissions WHERE admission_id = CAST(? AS uuid) RETURNING tenant_id, queue'),
            [$admissionId]
        );
        if ($openAdmission !== false) {
            $this->executeControlStatement(
                'INSERT INTO %s.tenant_admission_ends (admission_id, tenant_id, queue, ended_at) VALUES (CAST(? AS uuid), ?, ?, pg_catalog.now()) ON CONFLICT (admission_id) DO NOTHING',
                [$admissionId, $openAdmission['tenant_id'], $openAdmission['queue']]
            );
        }
        if (!$isChargedToTenant) {
            return null;
        }
        $chargedTenantId = $connection->fetchOne(
            $this->qualify('UPDATE %s.tenant_admission_ends SET charged = true WHERE admission_id = CAST(? AS uuid) AND NOT charged RETURNING tenant_id'),
            [$admissionId]
        );
        return $chargedTenantId !== false ? (string)$chargedTenantId : null;
    }

    /**
     * Multi-tenant: closes an admission whose fetch spent the whole fetch deadline on its tenant's database (measured
     * by the consumer, the platform's time left out) and counts it once as a stall of the tenant
     * ({@see endTenantAdmission()}; a kill event of the same admission does not count it again)
     */
    public function closeTenantAdmissionAsStall(DriveTenantAdmission $driveTenantAdmission): void
    {
        if ($driveTenantAdmission->admissionId === '') {
            return;
        }
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $chargedTenantId = $this->endTenantAdmission($driveTenantAdmission->admissionId, true);
            if ($chargedTenantId !== null) {
                $this->recordTenantBreakerFailure($chargedTenantId, DriveTenantBreakerService::FAILURE_THRESHOLD, DriveTenantBreakerService::FAILURE_WINDOW_SECONDS, DriveTenantBreakerService::FIRST_PROBE_SECONDS, DriveTenantBreakerService::MAX_PROBE_SECONDS);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    public function closeTenantAdmission(DriveTenantAdmission $driveTenantAdmission): void
    {
        if ($driveTenantAdmission->admissionId === '') {
            return;
        }
        $this->executeControlStatement('DELETE FROM %s.tenant_admissions WHERE admission_id = ?', [$driveTenantAdmission->admissionId]);
    }

    protected function noteTenantQueueServedOf(string $queueName, string $tenantId): void
    {
        $this->executeControlStatement(
            'INSERT INTO %s.tenant_queues AS state (queue, tenant_id, hint_seq, last_served_at) VALUES (?, ?, 0, pg_catalog.now())
             ON CONFLICT (queue, tenant_id) DO UPDATE SET last_served_at = pg_catalog.now()',
            [$queueName, $tenantId]
        );
    }

    /**
     * Multi-tenant: records that the database with this server identity (`system_identifier` of its cluster, its
     * database OID) is `$tenantId`'s and answers the tenant that holds it — `$tenantId` itself, or another tenant (the
     * caller then refuses to serve). A tenant holds one database: a second identity for the same tenant (its database
     * was moved) answers the tenant id with the suffix {@see TENANT_DATABASE_MOVED_SUFFIX}, so the caller refuses too
     * until the operator removes the old row (docs/operations.md › Tenants › Moving a tenant's database).
     */
    public function claimTenantDatabaseIdentity(string $systemIdentifier, int $databaseOid, string $tenantId): string
    {
        $connection = $this->getConnection();
        $connection->executeStatement(
            $this->qualify('INSERT INTO %s.tenant_databases (system_identifier, database_oid, tenant_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING'),
            [$systemIdentifier, $databaseOid, $tenantId]
        );
        $holderTenantId = $connection->fetchOne(
            $this->qualify('SELECT tenant_id FROM %s.tenant_databases WHERE system_identifier = ? AND database_oid = ?'),
            [$systemIdentifier, $databaseOid]
        );
        if ($holderTenantId === false) {
            // the tenant already holds another database (the unique index refused this one)
            return $tenantId . self::TENANT_DATABASE_MOVED_SUFFIX;
        }
        return (string)$holderTenantId;
    }

    /**
     * Multi-tenant: counts a failure of a tenant's own resources. `$threshold` failures within `$windowSeconds` open
     * the breaker (a threshold of 1 opens it at once: a failed probe, a stalled fetch); an open breaker stays open
     * (only the prober's probe closes it). The probe of a breaker that just opened is due after `$firstProbeSeconds`,
     * doubled per opening in a row up to `$maxProbeSeconds` (the exponent capped: no overflow after many openings).
     */
    public function recordTenantBreakerFailure(string $tenantId, int $threshold, int $windowSeconds, int $firstProbeSeconds, int $maxProbeSeconds): DriveTenantBreakerState
    {
        $opensNow = '(:threshold <= 1 OR (COALESCE(breaker.window_started_at >= pg_catalog.now() - pg_catalog.make_interval(secs => :windowSeconds), false) AND breaker.failure_count + 1 >= :threshold))';
        $row = $this->executeControlStatementReturningRow(
            'INSERT INTO %s.tenant_breakers AS breaker (tenant_id, failure_count, window_started_at, is_open, probe_due_at, open_count)
             VALUES (:tenantId, 1, pg_catalog.now(), :threshold <= 1, CASE WHEN :threshold <= 1 THEN pg_catalog.now() + pg_catalog.make_interval(secs => :firstProbeSeconds) END, CASE WHEN :threshold <= 1 THEN 1 ELSE 0 END)
             ON CONFLICT (tenant_id) DO UPDATE SET
                failure_count = CASE WHEN breaker.is_open THEN breaker.failure_count
                    WHEN breaker.window_started_at IS NULL OR breaker.window_started_at < pg_catalog.now() - pg_catalog.make_interval(secs => :windowSeconds) THEN 1
                    ELSE breaker.failure_count + 1 END,
                window_started_at = CASE WHEN breaker.is_open THEN breaker.window_started_at
                    WHEN breaker.window_started_at IS NULL OR breaker.window_started_at < pg_catalog.now() - pg_catalog.make_interval(secs => :windowSeconds) THEN pg_catalog.now()
                    ELSE breaker.window_started_at END,
                is_open = breaker.is_open OR ' . $opensNow . ',
                probe_due_at = CASE WHEN breaker.is_open THEN breaker.probe_due_at
                    WHEN ' . $opensNow . ' THEN pg_catalog.now() + pg_catalog.make_interval(secs => ' . static::buildProbeBackoffExpression() . ')
                    ELSE breaker.probe_due_at END,
                open_count = CASE WHEN NOT breaker.is_open AND ' . $opensNow . ' THEN breaker.open_count + 1 ELSE breaker.open_count END,
                changed_at = pg_catalog.now()
             RETURNING tenant_id, failure_count, is_open, pg_catalog.date_part(\'epoch\', probe_due_at)::bigint AS probe_due_at, open_count',
            ['tenantId' => $tenantId, 'threshold' => $threshold, 'windowSeconds' => $windowSeconds, 'firstProbeSeconds' => $firstProbeSeconds, 'maxProbeSeconds' => $maxProbeSeconds]
        );
        return $this->buildTenantBreakerState($row, $tenantId);
    }

    /**
     * The seconds to the next probe of a breaker (named parameters `firstProbeSeconds`, `maxProbeSeconds`): doubled per
     * opening in a row, the exponent capped at {@see MAX_PROBE_BACKOFF_EXPONENT} so no integer overflows however long
     * a tenant stays down
     */
    public static function buildProbeBackoffExpression(): string
    {
        return 'LEAST(:maxProbeSeconds::bigint, :firstProbeSeconds::bigint * pg_catalog.power(2, LEAST(breaker.open_count, ' . self::MAX_PROBE_BACKOFF_EXPONENT . '))::bigint)::integer';
    }

    /**
     * Multi-tenant: the result of the prober's probe of a tenant. A success closes the breaker (no failures); it clears
     * the backoff only when the probe proved the tenant's database takes writes (`$isWriteProven`): a database that
     * answers reads but refuses writes (a read-only standby) opens again at the first write, and its next probe then
     * waits longer, never the first backoff again. A failure of an open breaker keeps it open and doubles the time to
     * the next probe.
     */
    public function recordTenantBreakerProbe(string $tenantId, bool $isSuccessful, int $firstProbeSeconds, int $maxProbeSeconds, bool $isWriteProven = true): DriveTenantBreakerState
    {
        if ($isSuccessful) {
            $row = $this->executeControlStatementReturningRow(
                'INSERT INTO %s.tenant_breakers AS breaker (tenant_id) VALUES (?)
                 ON CONFLICT (tenant_id) DO UPDATE SET failure_count = 0, window_started_at = NULL, is_open = false, probe_due_at = NULL, open_count = ' . ($isWriteProven ? '0' : 'breaker.open_count') . ', changed_at = pg_catalog.now()
                 RETURNING tenant_id, failure_count, is_open, pg_catalog.date_part(\'epoch\', probe_due_at)::bigint AS probe_due_at, open_count',
                [$tenantId]
            );
            return $this->buildTenantBreakerState($row, $tenantId);
        }
        $row = $this->executeControlStatementReturningRow(
            'UPDATE %s.tenant_breakers AS breaker SET
                probe_due_at = pg_catalog.now() + pg_catalog.make_interval(secs => ' . static::buildProbeBackoffExpression() . '),
                open_count = LEAST(breaker.open_count + 1, 1000000), changed_at = pg_catalog.now()
             WHERE tenant_id = :tenantId AND is_open
             RETURNING tenant_id, failure_count, is_open, pg_catalog.date_part(\'epoch\', probe_due_at)::bigint AS probe_due_at, open_count',
            ['maxProbeSeconds' => $maxProbeSeconds, 'firstProbeSeconds' => $firstProbeSeconds, 'tenantId' => $tenantId]
        );
        return $row === null ? $this->findTenantBreakerState($tenantId) : $this->buildTenantBreakerState($row, $tenantId);
    }

    /** Multi-tenant: the breaker of a tenant (closed when the store has no row for it) */
    public function findTenantBreakerState(string $tenantId): DriveTenantBreakerState
    {
        $row = $this->getConnection()->fetchAssociative(
            $this->qualify('SELECT tenant_id, failure_count, is_open, pg_catalog.date_part(\'epoch\', probe_due_at)::bigint AS probe_due_at, open_count FROM %s.tenant_breakers WHERE tenant_id = ?'),
            [$tenantId]
        );
        return $this->buildTenantBreakerState($row === false ? null : $row, $tenantId);
    }

    /** @return string[] the tenants whose breaker is open */
    public function findOpenBreakerTenantIds(): array
    {
        return array_map('strval', $this->getConnection()->fetchFirstColumn($this->qualify('SELECT tenant_id FROM %s.tenant_breakers WHERE is_open ORDER BY tenant_id')));
    }

    /**
     * One statement in its own transaction (the trusted search path and timeout per transaction) that answers a row
     *
     * @param array<int, mixed> $parameters
     * @return array<string, mixed>|null
     */
    protected function executeControlStatementReturningRow(string $sql, array $parameters): ?array
    {
        $row = $this->getConnection()->transactional(fn (Connection $connection): array|false => $connection->fetchAssociative($this->qualify($sql), $parameters));
        return $row === false ? null : $row;
    }

    /** @param array<string, mixed>|null $row */
    protected function buildTenantBreakerState(?array $row, string $tenantId): DriveTenantBreakerState
    {
        if ($row === null) {
            return DriveTenantBreakerState::createClosed($tenantId, time());
        }
        return new DriveTenantBreakerState(
            (string)$row['tenant_id'],
            (bool)$row['is_open'],
            (int)$row['failure_count'],
            $row['probe_due_at'] === null ? null : (int)$row['probe_due_at'],
            (int)$row['open_count'],
            time()
        );
    }
}

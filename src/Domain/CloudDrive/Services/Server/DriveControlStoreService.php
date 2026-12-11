<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLeases;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The control store of the job queue (docs/operations.md › Job queue): leases of admitted rows, deaths per job
 * (`originUuid`), the replay ledger, the supervisors' kill records and heartbeats. It lives outside the rows a holder of
 * the database credentials writes (`delivered_at`, headers): its own schema (`controlStore.schema`, default
 * `drive_control`), reached through its own connection that is never a Core scope.
 *
 * - **Where.** `PLATFORM_DB_DRIVE_CONTROL_HOST` / `_PORT` / `_DATABASE` / `_USER` / `_PASSWORD` when set (a database
 *   or a role of its own, the recommended setup: the application role cannot write it); else the service's own
 *   database through its direct host (`PLATFORM_DB_DEFAULT_DIRECT_HOST`, …).
 * - **Schema.** Created by `app:drive:schema:apply` ({@see buildSchemaStatements()}).
 * - **Before the schema (or unreachable).** {@see isAvailable()} is false: the consumers fetch nothing (fail closed:
 *   no job runs without its replay, age and death checks), an issues-log error at most every
 *   {@see UNAVAILABLE_LOG_INTERVAL_SECONDS}. Checked again after {@see AVAILABILITY_RECHECK_SECONDS}.
 * - **Credentials.** With the default (the service's own database and role) a holder of the application's database
 *   credentials can also write the ledger; the replay check then binds only writers without those rights. A control
 *   store of its own (`PLATFORM_DB_DRIVE_CONTROL_*`, a role the application role is not) is the deployment that closes
 *   it ({@see hasOwnDatabase()}).
 */
class DriveControlStoreService extends Service
{
    public const string ENV_PREFIX = 'PLATFORM_DB_DRIVE_CONTROL_';

    public const string DEFAULT_SCHEMA = 'drive_control';

    public const int AVAILABILITY_RECHECK_SECONDS = 30;

    public const int UNAVAILABLE_LOG_INTERVAL_SECONDS = 600;

    public const int CONNECT_TIMEOUT_SECONDS = 3;

    /** The tables of the control store, in creation order */
    public const array TABLE_NAMES = ['leases', 'deaths', 'replay_ledger', 'kills', 'heartbeats'];

    protected ?Connection $controlStoreConnection = null;

    protected ?bool $isAvailableMemo = null;

    protected int $availabilityCheckedAt = 0;

    protected int $unavailableLoggedAt = 0;

    /**
     * Whether the control store is reachable and has its tables; memoised per process, rechecked after
     * {@see AVAILABILITY_RECHECK_SECONDS} when it was not.
     */
    public function isAvailable(): bool
    {
        if ($this->isAvailableMemo === true || ($this->isAvailableMemo === false && time() - $this->availabilityCheckedAt < self::AVAILABILITY_RECHECK_SECONDS)) {
            return $this->isAvailableMemo;
        }
        $this->availabilityCheckedAt = time();
        try {
            $missingTableCount = (int)$this->getConnection()->fetchOne(
                'SELECT count(*) FROM unnest(CAST(? AS text[])) AS expected(name) WHERE to_regclass(? || \'.\' || expected.name) IS NULL',
                ['{' . implode(',', self::TABLE_NAMES) . '}', $this->getSchemaName()]
            );
            $this->isAvailableMemo = $missingTableCount === 0;
            if (!$this->isAvailableMemo) {
                $this->logUnavailable('the tables of schema ' . $this->getSchemaName() . ' are missing (run app:drive:schema:apply)');
            }
        } catch (Throwable $throwable) {
            $this->isAvailableMemo = false;
            $this->resetConnection();
            $this->logUnavailable($throwable::class . ': ' . $throwable->getMessage());
        }
        return $this->isAvailableMemo;
    }

    /** Forgets the availability memo (tests, after a schema apply) */
    public function forgetAvailability(): void
    {
        $this->isAvailableMemo = null;
        $this->availabilityCheckedAt = 0;
    }

    /**
     * Claims a lease of a consumer for one fetch; null while the control store is not available.
     */
    public function claimLease(string $consumerId, string $queueName, int $deadlineSeconds): ?DriveQueueLease
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $now = time();
        $driveQueueLease = DriveQueueLease::create(DriveMessageIdentityStamp::generateUuid(), $consumerId, $queueName, $now, $now + $deadlineSeconds);
        $this->executeControlStatement(
            'INSERT INTO %s.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline) VALUES (?, ?, ?, ?, to_timestamp(?), to_timestamp(?))',
            [$driveQueueLease->leaseId, $consumerId, $driveQueueLease->tenantId, $queueName, $driveQueueLease->admittedAt, $driveQueueLease->deadline]
        );
        return $driveQueueLease;
    }

    /**
     * Attaches the fetched row to the lease and moves its deadline to the handler's. False when another live lease
     * already holds the same uuid (a row made available again by hand while it is being handled).
     */
    public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, string $originUuid, int $handleDeadlineSeconds): bool
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            // admission and completion of one uuid are serialised: a copy checked while the original was being handled
            // sees the original's ledger entry here, after the lock, never a gap between its check and its attach
            $this->lockMessageUuid($messageUuid, $driveQueueLease->tenantId);
            if ($this->isReplayed($messageUuid, $driveQueueLease->tenantId)) {
                $connection->commit();
                return false;
            }
            $this->executeControlStatement(
                'UPDATE %s.leases SET message_id = ?, message_uuid = ?, origin_uuid = ?, deadline = to_timestamp(?) WHERE lease_id = ? AND closed_at IS NULL',
                [$messageId, $messageUuid, $originUuid, time() + $handleDeadlineSeconds, $driveQueueLease->leaseId]
            );
            $connection->commit();
        } catch (UniqueConstraintViolationException) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            return false;
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        $driveQueueLease->messageId = $messageId;
        $driveQueueLease->messageUuid = $messageUuid;
        $driveQueueLease->originUuid = $originUuid;
        return true;
    }

    /**
     * Closes a live lease; an ack or reject also writes its uuid into the replay ledger (a copy of the row is refused
     * as REPLAYED from then on).
     */
    public function closeLease(string $leaseId, string $outcome, ?string $messageUuidForLedger = null): void
    {
        if (!$this->isAvailable()) {
            return;
        }
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            if ($messageUuidForLedger !== null) {
                $this->lockMessageUuid($messageUuidForLedger);
            }
            $this->executeControlStatement('UPDATE %s.leases SET closed_at = now(), outcome = ? WHERE lease_id = ? AND closed_at IS NULL', [$outcome, $leaseId]);
            if ($messageUuidForLedger !== null) {
                $this->recordInReplayLedger($messageUuidForLedger, $outcome);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /** A transaction lock per message uuid (attach and close of one uuid never interleave) */
    protected function lockMessageUuid(string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $this->getConnection()->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['clouddrive-queue-message:' . $tenantId . ':' . $messageUuid]);
    }

    /** Writes a uuid into the replay ledger (a row moved to `drive_failed` too) */
    public function recordInReplayLedger(string $messageUuid, string $outcome, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): void
    {
        $this->executeControlStatement(
            'INSERT INTO %s.replay_ledger (tenant_id, message_uuid, outcome, recorded_at) VALUES (?, ?, ?, now()) ON CONFLICT DO NOTHING',
            [$tenantId, $messageUuid, $outcome]
        );
    }

    public function isReplayed(string $messageUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): bool
    {
        return $this->isAvailable() && (bool)$this->getConnection()->fetchOne(
            $this->qualify('SELECT EXISTS (SELECT 1 FROM %s.replay_ledger WHERE tenant_id = ? AND message_uuid = ?)'),
            [$tenantId, $messageUuid]
        );
    }

    /** How often the job of `originUuid` took a consumer down */
    public function countDeaths(string $queueName, string $originUuid, string $tenantId = DriveQueueLease::DEFAULT_TENANT_ID): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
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
                $this->executeControlStatement('UPDATE %s.leases SET closed_at = now(), outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_ABANDONED, $leaseId]);
                $connection->commit();
                return null;
            }
            $this->executeControlStatement('UPDATE %s.leases SET closed_at = now(), outcome = ? WHERE lease_id = ?', [DriveQueueLease::OUTCOME_DIED, $leaseId]);
            $deathCount = (int)$connection->fetchOne(
                $this->qualify('INSERT INTO %s.deaths (tenant_id, queue, origin_uuid, death_count, last_death_at) VALUES (?, ?, ?, 1, now())
                    ON CONFLICT (tenant_id, queue, origin_uuid) DO UPDATE SET death_count = %s.deaths.death_count + 1, last_death_at = now()
                    RETURNING death_count'),
                [$leaseRow['tenant_id'], $leaseRow['queue'], $leaseRow['origin_uuid']]
            );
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
                WHERE lease.closed_at IS NULL AND lease.deadline < now() - make_interval(secs => ?)
                  AND (heartbeat.beat_at IS NULL OR heartbeat.beat_at < now() - make_interval(secs => ?))'),
            [$graceSeconds, $heartbeatStaleSeconds]
        );
        foreach ($leaseIds as $leaseId) {
            $this->recordDeathOfLease((string)$leaseId);
        }
        return count($leaseIds);
    }

    /** Deletes ledger entries, death counters and closed leases older than `$maxAgeSeconds` */
    public function pruneOldRecords(int $maxAgeSeconds): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        $deletedRows = 0;
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.replay_ledger WHERE recorded_at < now() - make_interval(secs => ?)', [$maxAgeSeconds]);
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.deaths WHERE last_death_at < now() - make_interval(secs => ?)', [$maxAgeSeconds]);
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.leases WHERE closed_at < now() - make_interval(secs => ?)', [$maxAgeSeconds]);
        $deletedRows += $this->executeControlStatement('DELETE FROM %s.kills WHERE killed_at < now() - make_interval(secs => ?)', [$maxAgeSeconds]);
        return $deletedRows;
    }

    /** A supervisor killed its consumer child at a passed deadline */
    public function recordKill(string $consumerId, string $queueName, string $phase, ?string $leaseId, string $reason): void
    {
        if (!$this->isAvailable()) {
            return;
        }
        $this->executeControlStatement(
            'INSERT INTO %s.kills (consumer_id, tenant_id, queue, phase, lease_id, reason, killed_at) VALUES (?, ?, ?, ?, ?, ?, now())',
            [$consumerId, DriveQueueLease::DEFAULT_TENANT_ID, $queueName, $phase, $leaseId, mb_substr($reason, 0, 500)]
        );
    }

    /** A supervisor's heartbeat (live consumers are those with a fresh one) */
    public function writeHeartbeat(string $consumerId, string $queueName, ?int $childProcessId, string $phase): void
    {
        if (!$this->isAvailable()) {
            return;
        }
        $this->executeControlStatement(
            'INSERT INTO %s.heartbeats (consumer_id, queue, child_pid, phase, beat_at) VALUES (?, ?, ?, ?, now())
             ON CONFLICT (consumer_id) DO UPDATE SET queue = EXCLUDED.queue, child_pid = EXCLUDED.child_pid, phase = EXCLUDED.phase, beat_at = now()',
            [$consumerId, $queueName, $childProcessId, $phase]
        );
    }

    /** The number of consumers of a queue with a heartbeat younger than `$freshSeconds` */
    public function countLiveConsumers(string $queueName, int $freshSeconds): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        return (int)$this->getConnection()->fetchOne(
            $this->qualify('SELECT count(*) FROM %s.heartbeats WHERE queue = ? AND beat_at >= now() - make_interval(secs => ?)'),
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
            'CREATE TABLE IF NOT EXISTS %s.kills (
                kill_id bigserial PRIMARY KEY,
                consumer_id text NOT NULL,
                tenant_id text NOT NULL,
                queue text NOT NULL,
                phase text NOT NULL,
                lease_id uuid NULL,
                reason text NOT NULL,
                killed_at timestamptz NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS %s.heartbeats (
                consumer_id text PRIMARY KEY,
                queue text NOT NULL,
                child_pid integer NULL,
                phase text NOT NULL,
                beat_at timestamptz NOT NULL
            )',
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
        $schemaName = Config::get('CloudDrive.Server.settings.controlStore.schema');
        return is_string($schemaName) && preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $schemaName) === 1 ? $schemaName : self::DEFAULT_SCHEMA;
    }

    /** Whether the control store has connection values of its own ({@see ENV_PREFIX}) */
    public function hasOwnDatabase(): bool
    {
        return (string)(Config::getEnv(self::ENV_PREFIX . 'HOST') ?: '') !== '';
    }

    /** The control store's own connection (never a Core scope, never the active one) */
    public function getConnection(): Connection
    {
        if ($this->controlStoreConnection !== null) {
            return $this->controlStoreConnection;
        }
        $prefix = $this->hasOwnDatabase() ? self::ENV_PREFIX : 'PLATFORM_DB_DEFAULT_';
        $hostVariable = $this->hasOwnDatabase() ? 'HOST' : 'DIRECT_HOST';
        $portVariable = $this->hasOwnDatabase() ? 'PORT' : 'DIRECT_PORT';
        $host = (string)(Config::getEnv($prefix . $hostVariable) ?: Config::getEnv($prefix . 'HOST') ?: '');
        $port = (string)(Config::getEnv($prefix . $portVariable) ?: Config::getEnv($prefix . 'PORT') ?: '5432');
        $this->controlStoreConnection = DriverManager::getConnection([
            'driverClass' => PdoPgSqlDriver::class,
            'host' => $host,
            'port' => (int)$port,
            'dbname' => (string)(Config::getEnv($prefix . 'DATABASE') ?: ''),
            'user' => (string)(Config::getEnv($prefix . 'USER') ?: ''),
            'password' => (string)(Config::getEnv($prefix . 'PASSWORD') ?: ''),
            'application_name' => 'clouddrive-control-store',
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => self::CONNECT_TIMEOUT_SECONDS,
        ]);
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

    protected function logUnavailable(string $reason): void
    {
        if (time() - $this->unavailableLoggedAt < self::UNAVAILABLE_LOG_INTERVAL_SECONDS) {
            return;
        }
        $this->unavailableLoggedAt = time();
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                DriveQueueControlException::withMessage('The control store of the job queue is not available: the consumers fetch nothing until it is back (' . $reason . ')'),
                LogLevel::ERROR,
                ['schema' => $this->getSchemaName()],
                false,
                IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER
            );
        } catch (Throwable) {
        }
    }
}

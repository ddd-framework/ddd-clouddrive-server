<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use LogicException;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use DateTimeImmutable;
use Doctrine\DBAL\Connection as DBALConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Throwable;

/**
 * Symfony's Doctrine connection of the drive's queue: a size-first fetch under `FOR UPDATE SKIP LOCKED` ({@see get()})
 * and a delivery counter per queue row: every fetch writes the
 * row's count + 1 into its headers (`X-Drive-Delivery-Count`) in the same transaction that marks it delivered, so a
 * delivery is counted before its handler runs, also when the handler then takes the worker down (out of memory, a
 * segfault) and the row comes back after `redeliver_timeout`. No schema change: the headers column holds JSON, and a
 * row written before the counter (no header) counts from 0. Symfony's serializers read only their own headers.
 */
#[Exclude]
class DriveDoctrineConnection extends Connection
{
    /** The partial index of delivered rows that keeps the next-due query of an idle queue at one row */
    public const string DELIVERED_INDEX_NAME = 'drive_messenger_delivered';

    /** The longest wait of the delivered index's concurrent build for older transactions ({@see ensureDeliveredIndex()}) */
    public const int DELIVERED_INDEX_LOCK_TIMEOUT_SECONDS = 10;

    /** PostgreSQL's `lock_not_available`: a `lock_timeout` ran out */
    public const string SQLSTATE_LOCK_NOT_AVAILABLE = '55P03';

    /** The connect timeout of {@see openDirectConnectionOfActiveScope()} */
    public const int DIRECT_CONNECT_TIMEOUT_SECONDS = 5;

    public const string DELIVERY_COUNT_HEADER = 'X-Drive-Delivery-Count';

    /** @var array<string, int> The delivery count of the rows this connection fetched, by row id */
    protected array $deliveryCountsByMessageId = [];

    /** The header a refused row carries in `drive_failed` (its reason code); not covered by the queue MAC */
    public const string REFUSAL_HEADER = 'X-Drive-Refusal';

    /** The key of a fetched row that was refused for its size before it was read (the transport logs it) */
    public const string OVERSIZED_ROW_KEY = 'driveOversizedRowBytes';

    /**
     * A row delivered before (its consumer died, its ack failed) goes behind the rows never delivered, unless it has
     * waited this long past its `redeliver_timeout`: a job that took a consumer down is not the first thing a consumer
     * (or a tenant whose quarantine just ended) runs again, and it is never starved by a backlog.
     */
    public const int REDELIVERY_DEFERRAL_SECONDS = 3600;

    /**
     * The row a fetch takes, locked (`FOR UPDATE SKIP LOCKED`): a redelivered row overdue by
     * {@see REDELIVERY_DEFERRAL_SECONDS}, else the first row never delivered (by `available_at`), else the first row due
     * again after `redeliver_timeout` (by `delivered_at`). Each step reads one row through an index.
     *
     * @return array<string, mixed>|false `id` and `row_bytes`
     */
    protected function findCandidateRow(string $tableName, DateTimeImmutable $now): array|false
    {
        $queueName = $this->configuration['queue_name'];
        $redeliverTimeoutSeconds = (int)$this->configuration['redeliver_timeout'];
        $selectColumns = sprintf('SELECT m.id, octet_length(m.body) + octet_length(m.headers) AS row_bytes FROM %s m', $tableName);
        $types = [Types::STRING, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE];
        $redeliveredQuery = $selectColumns . ' WHERE m.queue_name = ? AND m.delivered_at IS NOT NULL AND m.delivered_at < ? AND m.available_at <= ?
            ORDER BY m.delivered_at ASC, m.id ASC LIMIT 1 FOR UPDATE SKIP LOCKED';
        $overdueRow = $this->driverConnection->fetchAssociative(
            $redeliveredQuery,
            [$queueName, $now->modify(sprintf('-%d seconds', $redeliverTimeoutSeconds + self::REDELIVERY_DEFERRAL_SECONDS)), $now],
            $types
        );
        if ($overdueRow !== false) {
            return $overdueRow;
        }
        $freshRow = $this->driverConnection->fetchAssociative(
            $selectColumns . ' WHERE m.queue_name = ? AND m.delivered_at IS NULL AND m.available_at <= ?
                ORDER BY m.available_at ASC, m.id ASC LIMIT 1 FOR UPDATE SKIP LOCKED',
            [$queueName, $now],
            [Types::STRING, Types::DATETIME_IMMUTABLE]
        );
        if ($freshRow !== false) {
            return $freshRow;
        }
        return $this->driverConnection->fetchAssociative(
            $redeliveredQuery,
            [$queueName, $now->modify(sprintf('-%d seconds', $redeliverTimeoutSeconds)), $now],
            $types
        );
    }

    /**
     * The connection of the active database scope (multi-tenant: the active tenant's database), bound before every
     * send, fetch and ack in both modes; a transport created before any tenant was entered holds no usable connection
     * until then (fail closed).
     */
    public function bindToActiveScope(): void
    {
        $this->driverConnection = EntityManagerFactory::getInstance()->getConnection();
    }

    /**
     * The time the earliest row of the queue is due (null: none), for the tenant's queue hint: a row not delivered at
     * its `available_at`, a delivered one that was never acknowledged (its consumer died, its ack failed, its uuid was
     * held) when `redeliver_timeout` has passed — else nobody would ask the tenant for it again
     */
    public function findNextAvailableAt(): ?int
    {
        return static::findNextDueAtOfQueue($this->driverConnection, $this->configuration['table_name'], $this->configuration['queue_name'], (int)$this->configuration['redeliver_timeout']);
    }

    /**
     * The earliest due time of `$queueName` in a job table, never later than the true one, in two index lookups of one
     * row each (no scan of the queue, however long it is): the first waiting row by `available_at` (the Messenger
     * index `queue_name, available_at, delivered_at, id`), and the first delivered row by `delivered_at` (the partial
     * index {@see DELIVERED_INDEX_NAME}) plus the redeliver timeout — a lower bound of every delivered row's due time
     * (a hint asked a moment early costs one empty fetch). Null: no row.
     */
    public static function findNextDueAtOfQueue(DBALConnection $connection, string $tableName, string $queueName, int $redeliverTimeoutSeconds): ?int
    {
        $nextDueAt = $connection->fetchOne(static::buildNextDueAtQuery($tableName), [$queueName, $queueName, $redeliverTimeoutSeconds]);
        return $nextDueAt === false || $nextDueAt === null ? null : (int)$nextDueAt;
    }

    /** The SQL of {@see findNextDueAtOfQueue()} (parameters: queue, queue, redeliver timeout in seconds) */
    public static function buildNextDueAtQuery(string $tableName): string
    {
        return sprintf('SELECT pg_catalog.date_part(\'epoch\', LEAST(
                (SELECT available_at FROM %1$s WHERE queue_name = ? AND delivered_at IS NULL ORDER BY available_at LIMIT 1),
                (SELECT delivered_at FROM %1$s WHERE queue_name = ? AND delivered_at IS NOT NULL ORDER BY delivered_at LIMIT 1) + pg_catalog.make_interval(secs => ?)
            ))::bigint', $tableName);
    }

    /**
     * The DDL of the partial index of delivered rows (`app:drive:schema:apply`; the queries work without it, slower),
     * built CONCURRENTLY: sends and fetches go on while it is built
     */
    public static function buildDeliveredIndexStatement(string $tableName): string
    {
        return sprintf('CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s (queue_name, delivered_at) WHERE delivered_at IS NOT NULL', self::DELIVERED_INDEX_NAME, $tableName);
    }

    /**
     * Creates the index of {@see buildDeliveredIndexStatement()} on a connection of its own to the active scope's direct
     * host ({@see openDirectConnectionOfActiveScope()}: past the pooler, so its session setting stays in its session),
     * closed afterwards; never on the pooled connection. CONCURRENTLY: sends and fetches go on while it is built. An
     * invalid index a failed earlier build left (IF NOT EXISTS would keep it) is dropped first. The build waits for
     * every older open transaction of the database: at most `$lockTimeoutSeconds` (`lock_timeout` of that session).
     * Null: the index is there and valid. Else why it is not (the queries work without it): the direct host not
     * reachable, the wait, or the database's own error. Its unfinished index is dropped when that can be done without waiting as well; else it
     * stays invalid (not used, kept up to date by writes) until the next apply rebuilds it.
     */
    public static function ensureDeliveredIndex(string $tableName, int $lockTimeoutSeconds = self::DELIVERED_INDEX_LOCK_TIMEOUT_SECONDS): ?string
    {
        $directConnection = static::openDirectConnectionOfActiveScope();
        try {
            try {
                // 1 valid, 0 invalid, no row: none (the first statement connects)
                $validity = $directConnection->fetchOne('SELECT CASE WHEN indisvalid THEN 1 ELSE 0 END FROM pg_catalog.pg_index WHERE indexrelid = pg_catalog.to_regclass(?)', [self::DELIVERED_INDEX_NAME]);
            } catch (\Doctrine\DBAL\Exception $exception) {
                return 'the direct host cannot be asked (' . $exception::class . ': ' . $exception->getMessage() . ')';
            }
            if ($validity !== false && (int)$validity === 1) {
                return null;
            }
            $directConnection->executeStatement(sprintf("SET lock_timeout = '%ds'", max(1, $lockTimeoutSeconds)));
            try {
                if ($validity !== false) {
                    $directConnection->executeStatement('DROP INDEX CONCURRENTLY IF EXISTS ' . self::DELIVERED_INDEX_NAME);
                }
                $directConnection->executeStatement(static::buildDeliveredIndexStatement($tableName));
                return null;
            } catch (\Doctrine\DBAL\Exception $exception) {
                // the unfinished index goes again if it can at once
                try {
                    $directConnection->executeStatement('DROP INDEX CONCURRENTLY IF EXISTS ' . self::DELIVERED_INDEX_NAME);
                } catch (\Doctrine\DBAL\Exception) {
                }
                $sqlState = $exception instanceof \Doctrine\DBAL\Exception\DriverException ? (string)$exception->getSQLState() : '';
                return $sqlState === self::SQLSTATE_LOCK_NOT_AVAILABLE
                    ? sprintf('an open transaction kept its concurrent build waiting past %d s', max(1, $lockTimeoutSeconds))
                    : $exception::class . ': ' . $exception->getMessage();
            }
        } finally {
            $directConnection->close();
        }
    }

    /**
     * A new connection to the active database scope's direct (non-pooled) host, as Core's named locks open theirs:
     * the scope provider's `directHost` / `directPort` (a tenant's `db/directHost`), else
     * `PLATFORM_DB_<SCOPE>_DIRECT_HOST` / `_DIRECT_PORT`; never the pooled port. The caller closes it.
     *
     * @throws LogicException when the scope has no direct host
     */
    public static function openDirectConnectionOfActiveScope(): DBALConnection
    {
        $scope = EntityManagerFactory::getActiveScope() ?? EntityManagerFactory::SCOPE_DEFAULT;
        $generation = EntityManagerFactory::getActiveScopeGeneration();
        $host = EntityManagerFactory::getDirectHostOfScope($scope, $generation);
        if ($host === null || $host === '') {
            throw new LogicException(EntityManagerFactory::getEnvName($scope, 'DIRECT_HOST') . ' is required: the delivered index is built past the pooler.');
        }
        $databaseScopeConnectionValues = EntityManagerFactory::getScopeConnectionValues($scope, $generation);
        if ($databaseScopeConnectionValues !== null) {
            $connectionParams = [
                'driver' => 'pdo_pgsql',
                'host' => $host,
                'port' => $databaseScopeConnectionValues->directPort ?? 5432,
                'user' => $databaseScopeConnectionValues->user,
                'password' => $databaseScopeConnectionValues->password,
                'dbname' => $databaseScopeConnectionValues->database,
            ];
        } else {
            $connectionParams = [
                'driver' => 'pdo_pgsql',
                'host' => $host,
                'port' => (int)(Config::getEnv(EntityManagerFactory::getEnvName($scope, 'DIRECT_PORT')) ?: 5432),
                'user' => (string)Config::getEnv(EntityManagerFactory::getEnvName($scope, 'USER')),
                'password' => (string)Config::getEnv(EntityManagerFactory::getEnvName($scope, 'PASSWORD')),
                'dbname' => (string)Config::getEnv(EntityManagerFactory::getEnvName($scope, 'DATABASE')),
            ];
        }
        $connectionParams[PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS] = self::DIRECT_CONNECT_TIMEOUT_SECONDS;
        return DriverManager::getConnection(EntityManagerFactory::getDialect()->connectionParams($connectionParams));
    }

    /**
     * The next available row, size first (docs/operations.md › Job queue): the row is locked with
     * `FOR UPDATE SKIP LOCKED` (two consumers never wait on one row) and its size is read in SQL; a row above
     * `$maxRowBytes` is moved raw to `drive_failed` without its body or headers reaching PHP and comes back as
     * `['id' => …, OVERSIZED_ROW_KEY => bytes]`. Any other row is marked delivered and counted (its headers carry the
     * new delivery count, the 1.0.3 counter that guards the queue while the control store is missing) in the same
     * transaction.
     *
     * @return array<string, mixed>|null
     * @throws Throwable
     */
    public function get(int $maxRowBytes = DriveQueueSerializer::DEFAULT_MAX_ROW_BYTES): ?array
    {
        $tableName = $this->configuration['table_name'];
        $now = new DateTimeImmutable('UTC');
        $this->driverConnection->beginTransaction();
        try {
            $candidateRow = $this->findCandidateRow($tableName, $now);
            if ($candidateRow === false) {
                $this->driverConnection->commit();
                return null;
            }
            $messageId = (string)$candidateRow['id'];
            $rowBytes = (int)$candidateRow['row_bytes'];
            if ($rowBytes > $maxRowBytes && $this->getQueueName() !== DriveDoctrineTransportFactory::FAILED_QUEUE_NAME) {
                $this->driverConnection->executeStatement(
                    sprintf('UPDATE %s SET queue_name = ?, delivered_at = NULL, available_at = ? WHERE id = ?', $tableName),
                    [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, $now, $messageId],
                    [Types::STRING, Types::DATETIME_IMMUTABLE, Types::STRING]
                );
                $this->driverConnection->commit();
                return ['id' => $messageId, self::OVERSIZED_ROW_KEY => $rowBytes];
            }
            $doctrineEnvelope = $this->driverConnection->fetchAssociative(sprintf('SELECT * FROM %s WHERE id = ?', $tableName), [$messageId]);
            $headers = is_string($doctrineEnvelope['headers'] ?? null) ? json_decode($doctrineEnvelope['headers'], true, 4) : null;
            $headers = is_array($headers) ? $headers : [];
            $deliveryCount = static::findDeliveryCountInHeaders($headers) + 1;
            $headers[self::DELIVERY_COUNT_HEADER] = (string)$deliveryCount;
            $this->driverConnection->executeStatement(
                sprintf('UPDATE %s SET delivered_at = ?, headers = ? WHERE id = ?', $tableName),
                [$now, json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $messageId],
                [Types::DATETIME_IMMUTABLE, Types::STRING, Types::STRING]
            );
            $this->driverConnection->commit();
            $doctrineEnvelope['headers'] = $headers;
            $this->deliveryCountsByMessageId[$messageId] = $deliveryCount;
            return $doctrineEnvelope;
        } catch (Throwable $throwable) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * Moves a received row raw (its body and MAC untouched) to `drive_failed` with its refusal reason in
     * {@see REFUSAL_HEADER}; it is never handed to a worker again (docs/operations.md › Job queue).
     *
     * @param array<string, mixed> $headers the row's headers as read
     */
    public function moveRawToFailedQueue(string $messageId, array $headers, string $reasonCode): void
    {
        $headers[self::REFUSAL_HEADER] = $reasonCode;
        unset($headers[self::DELIVERY_COUNT_HEADER]);
        $this->driverConnection->executeStatement(
            sprintf('UPDATE %s SET queue_name = ?, delivered_at = NULL, available_at = ?, headers = ? WHERE id = ?', $this->configuration['table_name']),
            [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, new DateTimeImmutable('UTC'), json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $messageId],
            [Types::STRING, Types::DATETIME_IMMUTABLE, Types::STRING, Types::STRING]
        );
    }

    /**
     * Makes a fetched row available again at once (`delivered_at` cleared), unhandled: the queue control could not
     * check it. Its delivery count goes back to `$deliveryCount - 1` (the count before this fetch; `$deliveryCount` is
     * the count the fetch wrote): a fetch that was never admitted is no delivery, so a control store that fails at
     * the attach never moves a job towards `jobs.maxDeliveries`.
     */
    public function releaseFetchedRow(string $messageId, int $deliveryCount): void
    {
        $tableName = $this->configuration['table_name'];
        $storedHeaders = $this->driverConnection->fetchOne(sprintf('SELECT headers FROM %s WHERE id = ?', $tableName), [$messageId], [Types::STRING]);
        $headers = is_string($storedHeaders) ? json_decode($storedHeaders, true, 4) : null;
        if (!is_array($headers)) {
            $this->driverConnection->executeStatement(sprintf('UPDATE %s SET delivered_at = NULL WHERE id = ?', $tableName), [$messageId], [Types::STRING]);
            return;
        }
        $previousDeliveryCount = max(0, $deliveryCount - 1);
        if ($previousDeliveryCount === 0) {
            unset($headers[self::DELIVERY_COUNT_HEADER]);
        } else {
            $headers[self::DELIVERY_COUNT_HEADER] = (string)$previousDeliveryCount;
        }
        $this->driverConnection->executeStatement(
            sprintf('UPDATE %s SET delivered_at = NULL, headers = ? WHERE id = ?', $tableName),
            [json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $messageId],
            [Types::STRING, Types::STRING]
        );
    }

    /**
     * Rows of this queue with their headers decoded, never their bodies decoded (the listing of `messenger:failed:*`;
     * a refused row is listed by the transport, not deleted).
     *
     * @return list<array<string, mixed>>
     */
    public function findRawRows(?int $limit = null, ?string $messageId = null): array
    {
        $sql = sprintf('SELECT * FROM %s WHERE queue_name = ?', $this->configuration['table_name']);
        $parameters = [$this->configuration['queue_name']];
        if ($messageId !== null) {
            $sql .= ' AND id = ?';
            $parameters[] = $messageId;
        }
        $sql .= ' ORDER BY available_at ASC, id ASC' . ($limit !== null ? ' LIMIT ' . max(1, $limit) : '');
        $rows = [];
        foreach ($this->driverConnection->fetchAllAssociative($sql, $parameters) as $row) {
            $headers = is_string($row['headers'] ?? null) ? json_decode($row['headers'], true, 4) : null;
            $row['headers'] = is_array($headers) ? $headers : [];
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * The delivery count a fetch of this connection wrote for a row (taken: asked once per delivery); 0 for a row it
     * did not fetch.
     */
    public function takeDeliveryCountOfFetchedMessage(string $messageId): int
    {
        $deliveryCount = $this->deliveryCountsByMessageId[$messageId] ?? 0;
        unset($this->deliveryCountsByMessageId[$messageId]);
        return $deliveryCount;
    }

    /**
     * @param array<string, mixed> $headers the row's decoded headers
     * @return int the count stored in them; 0 for a row without one (written before the counter) or a broken value
     */
    public static function findDeliveryCountInHeaders(array $headers): int
    {
        $storedCount = $headers[self::DELIVERY_COUNT_HEADER] ?? null;
        if (is_int($storedCount)) {
            return max(0, $storedCount);
        }
        return is_string($storedCount) && ctype_digit($storedCount) ? (int)$storedCount : 0;
    }

    /** The queue this connection reads and writes */
    public function getQueueName(): string
    {
        return (string)$this->configuration['queue_name'];
    }

    /**
     * Sends an encoded job into another queue of the same table and removes the received row, in one transaction.
     *
     * @param array<string, mixed> $encodedEnvelope the serializer's `body` and `headers`
     * @throws Throwable
     */
    public function moveToQueue(string $messageId, array $encodedEnvelope, string $targetQueueName): string
    {
        $targetConnection = new static(['queue_name' => $targetQueueName] + $this->configuration, $this->driverConnection);
        $this->driverConnection->beginTransaction();
        try {
            $targetMessageId = $targetConnection->send((string)$encodedEnvelope['body'], is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : []);
            $this->ack($messageId);
            $this->driverConnection->commit();
            return $targetMessageId;
        } catch (Throwable $throwable) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }
            throw $throwable;
        }
    }
}

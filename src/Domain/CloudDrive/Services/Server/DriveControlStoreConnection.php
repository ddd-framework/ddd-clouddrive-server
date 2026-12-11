<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

/**
 * The control store's connection (DBAL `wrapperClass` of {@see DriveControlStoreService::getConnection()}): it keeps
 * **no session state**, so it may run through a transaction pooler that hands the same server connection to the
 * application (docs/operations.md › Job queue › Control store, Pooler).
 *
 * - Every statement runs in a transaction: a statement outside one gets its own (begin, statement, commit).
 * - Every transaction starts with `set_config(…, true)` (the `SET LOCAL` of a function call) for the trusted
 *   `search_path` ({@see DriveControlStoreService::TRUSTED_SEARCH_PATH}) and the `statement_timeout`
 *   ({@see DriveControlStoreService::STATEMENT_TIMEOUT_MILLISECONDS}); both end with the transaction. The call itself
 *   names `pg_catalog`, so it runs before any search path is trusted.
 */
#[Exclude]
class DriveControlStoreConnection extends Connection
{
    public const string TRANSACTION_SETTINGS_SQL = "SELECT pg_catalog.set_config('search_path', ?, true), pg_catalog.set_config('statement_timeout', ?, true)";

    public function beginTransaction()
    {
        $result = parent::beginTransaction();
        if ($this->getTransactionNestingLevel() === 1) {
            parent::executeQuery(self::TRANSACTION_SETTINGS_SQL, [DriveControlStoreService::TRUSTED_SEARCH_PATH, (string)DriveControlStoreService::STATEMENT_TIMEOUT_MILLISECONDS])->free();
        }
        return $result;
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param array<int, mixed>|array<string, mixed> $types
     */
    public function executeQuery(string $sql, array $params = [], $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        if ($this->isTransactionActive()) {
            return parent::executeQuery($sql, $params, $types, $qcp);
        }
        // pdo_pgsql holds the whole result on the client: it stays readable after the commit
        return $this->runInOwnTransaction(fn (): Result => parent::executeQuery($sql, $params, $types, $qcp));
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param array<int, mixed>|array<string, mixed> $types
     */
    public function executeStatement($sql, array $params = [], array $types = [])
    {
        if ($this->isTransactionActive()) {
            return parent::executeStatement($sql, $params, $types);
        }
        return $this->runInOwnTransaction(fn (): int|string => parent::executeStatement($sql, $params, $types));
    }

    /**
     * Runs one statement in a transaction of its own (with the transaction settings)
     *
     * @template T
     * @param callable(): T $statement
     * @return T
     * @throws Throwable
     */
    protected function runInOwnTransaction(callable $statement): mixed
    {
        $this->beginTransaction();
        try {
            $result = $statement();
            $this->commit();
            return $result;
        } catch (Throwable $throwable) {
            if ($this->isTransactionActive()) {
                $this->rollBack();
            }
            throw $throwable;
        }
    }
}

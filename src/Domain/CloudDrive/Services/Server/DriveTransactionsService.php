<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Services\Service;
use Doctrine\DBAL\Connection;
use Throwable;

/**
 * Runs a method of the caller in a transaction of the domain connection, with its arguments passed on (the caller
 * hands `$this->method(...)`, no closure): {@see runInTransaction()} opens a transaction, or inside an open one a
 * savepoint of its own (a failed work rolls back to it and leaves the outer transaction usable),
 * {@see runInCurrentOrNewTransaction()} joins an open transaction as it is and opens one only when none is open.
 */
class DriveTransactionsService extends Service
{
    /** Prefix of the savepoints {@see runInTransaction()} sets inside an open transaction */
    public const string SAVEPOINT_NAME_PREFIX = 'drive_work_';

    /** Counts the savepoints of the process, so nested calls get distinct names */
    protected static int $savepointCount = 0;

    /**
     * Runs the work in a transaction of its own. Inside an open transaction (the request's, opened by the drive's
     * request subscriber) it sets a savepoint instead: a work that throws is rolled back to that savepoint only, the
     * outer transaction stays usable and can still be committed (DBAL's nested `beginTransaction()` without
     * savepoints would mark the whole transaction rollback-only, and its commit would fail).
     *
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     * @throws Throwable what the work threw, after the rollback
     */
    public function runInTransaction(callable $work, mixed ...$arguments): mixed
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        if ($connection->isTransactionActive()) {
            return $this->runInSavepoint($connection, $work, ...$arguments);
        }
        $connection->beginTransaction();
        try {
            $result = $work(...$arguments);
            $connection->commit();
            return $result;
        } catch (Throwable $throwable) {
            $connection->rollBack();
            throw $throwable;
        }
    }

    /**
     * Runs the work between a savepoint and its release; a work that throws is rolled back to the savepoint.
     *
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     * @throws Throwable what the work threw, after the rollback to the savepoint
     */
    protected function runInSavepoint(Connection $connection, callable $work, mixed ...$arguments): mixed
    {
        $savepointName = static::SAVEPOINT_NAME_PREFIX . (++static::$savepointCount);
        $connection->createSavepoint($savepointName);
        try {
            $result = $work(...$arguments);
            $connection->releaseSavepoint($savepointName);
            return $result;
        } catch (Throwable $throwable) {
            $connection->rollbackSavepoint($savepointName);
            throw $throwable;
        }
    }

    /**
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     * @throws Throwable
     */
    public function runInCurrentOrNewTransaction(callable $work, mixed ...$arguments): mixed
    {
        if (EntityManagerFactory::getInstance()->getConnection()->isTransactionActive()) {
            return $work(...$arguments);
        }
        return $this->runInTransaction($work, ...$arguments);
    }
}

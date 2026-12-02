<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Runs a method of the caller in a transaction of the domain connection, with its arguments passed on (the caller
 * hands `$this->method(...)`, no closure): {@see runInTransaction()} like DBAL's `transactional()` (inside an open
 * transaction a savepoint), {@see runInCurrentOrNewTransaction()} joins an open transaction as it is and opens one
 * only when none is open.
 */
class DriveTransactionsService extends Service
{
    /**
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     * @throws Throwable what the work threw, after the rollback
     */
    public function runInTransaction(callable $work, mixed ...$arguments): mixed
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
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

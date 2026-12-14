<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\Virtual\VirtualEntityRegistry;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDatabaseContentionException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PDOException;
use Throwable;

/**
 * Runs a method of the caller in a transaction of the domain connection, with its arguments passed on (the caller
 * hands `$this->method(...)`, no closure): {@see runInTransaction()} opens a transaction, or inside an open one a
 * savepoint of its own (a failed work rolls back to it and leaves the outer transaction usable),
 * {@see runInCurrentOrNewTransaction()} joins an open transaction as it is and opens one only when none is open. Inside
 * a queue job a transaction of its own commits only while the job still holds the live lease of its message
 * ({@see DriveQueueConsumerService::assertCurrentLeaseIsLive()}; it is rolled back otherwise).
 */
class DriveTransactionsService extends Service
{
    /** Prefix of the savepoints {@see runInTransaction()} sets inside an open transaction */
    public const string SAVEPOINT_NAME_PREFIX = 'drive_work_';

    /** Prefix of the savepoints {@see runRetryingOnContention()} sets before each try inside an open transaction */
    public const string CONTENTION_SAVEPOINT_NAME_PREFIX = 'drive_attempt_';

    /** The tries of a work that loses a deadlock or a serialization conflict ({@see runRetryingOnContention()}) */
    public const int MAX_CONTENTION_ATTEMPTS = 3;

    /** The wait before the n-th retry: a random value between n and 3n times this (jitter, so the losers do not meet again) */
    public const int CONTENTION_RETRY_BASE_MILLISECONDS = 20;

    /** @var string[] SQLSTATEs of a lost deadlock or serialization conflict (PostgreSQL 40P01, 40001) */
    public const array CONTENTION_SQLSTATES = ['40001', '40P01'];

    /** @var int[] Driver error codes of the same on MariaDB / MySQL (1213 deadlock, 1205 lock wait timeout) */
    public const array CONTENTION_DRIVER_ERROR_CODES = [1213, 1205];

    /** Counts the savepoints of the process, so nested calls get distinct names */
    protected static int $savepointCount = 0;

    /**
     * Runs the work in a transaction of its own. Inside an open transaction (the request's, opened by the drive's
     * request subscriber) it sets a savepoint instead: a work that throws is rolled back to that savepoint only, the
     * outer transaction stays usable and can still be committed (DBAL's nested `beginTransaction()` without
     * savepoints would mark the whole transaction rollback-only, and its commit would fail). A transaction of its own
     * runs the work queued for after the commit ({@see DriveAfterCommitService}) right after its commit and drops the
     * work queued inside it at its rollback.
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
        $driveAfterCommitService = $this->getDriveAfterCommitService();
        $pendingWorkCountBefore = $driveAfterCommitService->countPending();
        $connection->beginTransaction();
        try {
            $result = $work(...$arguments);
            // lease fencing: a queue job whose lease was taken over commits nothing (a no-op outside a job)
            DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive('the commit of a drive transaction');
            $connection->commit();
        } catch (Throwable $throwable) {
            $connection->rollBack();
            // rolled back: the work it queued for after its commit goes with it
            $driveAfterCommitService->discardPendingRegisteredAfter($pendingWorkCountBefore);
            throw $throwable;
        }
        $this->runPendingWorkAfterOutermostCommit($connection);
        return $result;
    }

    /**
     * Runs the work queued for after a commit once the outermost transaction committed: outside a request (a queue
     * consumer, a command) no other code runs it, and work left waiting would end the consumer before its ack
     * ({@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueWorkerSubscriber::findLeaveRefusal()}). Nothing
     * while a transaction is still open (a commit someone else began around it).
     */
    protected function runPendingWorkAfterOutermostCommit(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            return;
        }
        $this->getDriveAfterCommitService()->runPending();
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

    /**
     * Runs the work and runs it again when it loses a deadlock or a serialization conflict against work running at the
     * same moment ({@see isContentionFailure()}): at most {@see MAX_CONTENTION_ATTEMPTS} tries, a random wait between
     * them ({@see CONTENTION_RETRY_BASE_MILLISECONDS}). Inside an open transaction each try runs after a savepoint of
     * its own and a lost try is rolled back to it (its locks released, the transaction usable again); without one each
     * try runs in a transaction of its own ({@see runInTransaction()}). Before a new try the rows the process cached
     * are forgotten (a lost try may have cached rows that were rolled back) and the work it left for after the commit
     * ({@see DriveAfterCommitService}) is dropped.
     *
     * No retry, the failure as it is: a work that ended the transaction itself (it committed early), and a contention
     * while work of before the call waits for the commit (it could not be told apart from the lost try's).
     *
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     * @throws DriveDatabaseContentionException the work lost on every try (503 `DATABASE_CONTENTION`, nothing saved)
     * @throws Throwable any other failure of the work
     */
    public function runRetryingOnContention(callable $work, mixed ...$arguments): mixed
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        for ($attemptNumber = 1; ; $attemptNumber++) {
            if (!$connection->isTransactionActive()) {
                try {
                    return $this->runInTransaction($work, ...$arguments);
                } catch (Throwable $throwable) {
                    if (!static::isContentionFailure($throwable)) {
                        throw $throwable;
                    }
                    $this->prepareNextTryAfterContention($throwable, $attemptNumber);
                    continue;
                }
            }
            $hadPendingWorkBefore = $this->getDriveAfterCommitService()->hasPending();
            $transactionNestingLevel = $connection->getTransactionNestingLevel();
            $savepointName = static::CONTENTION_SAVEPOINT_NAME_PREFIX . (++static::$savepointCount);
            $connection->createSavepoint($savepointName);
            try {
                $result = $work(...$arguments);
            } catch (Throwable $throwable) {
                $isSavepointLive = $connection->isTransactionActive() && $connection->getTransactionNestingLevel() === $transactionNestingLevel;
                if (!static::isContentionFailure($throwable) || !$isSavepointLive || $hadPendingWorkBefore) {
                    throw $throwable;
                }
                try {
                    $connection->rollbackSavepoint($savepointName);
                } catch (Throwable) {
                    // MariaDB rolls the whole transaction back on a deadlock: the savepoint is gone with it
                    throw DriveDatabaseContentionException::forLostContention($throwable);
                }
                $this->getDriveAfterCommitService()->discardPending();
                $this->prepareNextTryAfterContention($throwable, $attemptNumber);
                continue;
            }
            if ($connection->isTransactionActive() && $connection->getTransactionNestingLevel() === $transactionNestingLevel) {
                $connection->releaseSavepoint($savepointName);
            }
            return $result;
        }
    }

    /**
     * A deadlock or serialization conflict anywhere in the chain of the throwable: DBAL's deadlock and lock-wait
     * exceptions, SQLSTATE {@see CONTENTION_SQLSTATES}, driver codes {@see CONTENTION_DRIVER_ERROR_CODES}
     */
    public static function isContentionFailure(Throwable $throwable): bool
    {
        for ($chainedThrowable = $throwable; $chainedThrowable !== null; $chainedThrowable = $chainedThrowable->getPrevious()) {
            if ($chainedThrowable instanceof DeadlockException || $chainedThrowable instanceof LockWaitTimeoutException) {
                return true;
            }
            if ($chainedThrowable instanceof DriverException && (in_array((string)$chainedThrowable->getSQLState(), static::CONTENTION_SQLSTATES, true) || in_array($chainedThrowable->getCode(), static::CONTENTION_DRIVER_ERROR_CODES, true))) {
                return true;
            }
            if ($chainedThrowable instanceof PDOException && in_array((string)($chainedThrowable->errorInfo[0] ?? $chainedThrowable->getCode()), static::CONTENTION_SQLSTATES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * After a lost try: the last try gives up with {@see DriveDatabaseContentionException}; else the cached rows are
     * forgotten and the process waits a random moment
     *
     * @throws DriveDatabaseContentionException
     */
    protected function prepareNextTryAfterContention(Throwable $throwable, int $attemptNumber): void
    {
        if ($attemptNumber >= static::MAX_CONTENTION_ATTEMPTS) {
            throw DriveDatabaseContentionException::forLostContention($throwable);
        }
        static::forgetCachedRowsAfterRollback();
        $waitMilliseconds = random_int(static::CONTENTION_RETRY_BASE_MILLISECONDS * $attemptNumber, static::CONTENTION_RETRY_BASE_MILLISECONDS * $attemptNumber * 3);
        usleep($waitMilliseconds * 1000);
    }

    /** Forgets the rows and entities the process cached: they may come from work that was rolled back */
    public static function forgetCachedRowsAfterRollback(): void
    {
        EntityManagerFactory::clearAllInstanceCaches();
        DoctrineEntityRegistry::clear();
        VirtualEntityRegistry::clear();
    }

    protected function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }
}

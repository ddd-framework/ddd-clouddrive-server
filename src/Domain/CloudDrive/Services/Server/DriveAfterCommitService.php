<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Transactions\DriveAfterCommitWork;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;
use Psr\Log\LogLevel;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Work that may only run once the database change it follows is committed: deleting objects from the store (a store
 * delete is no part of a transaction, and a rolled back purge must find its objects). Registered work runs at once
 * when no transaction is open; inside one it waits until the outermost commit and is dropped with a rollback: the
 * request's ({@see \DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber}), or outside a request
 * (a queue consumer, a command) the transaction {@see DriveTransactionsService::runInTransaction()} opened. A nested
 * `commit()` only releases a savepoint, so it never runs the work.
 */
class DriveAfterCommitService extends Service implements WorkerStateResetterInterface, ResetInterface
{
    /** @var DriveAfterCommitWork[] in the order of registration */
    protected array $pendingWork = [];

    /**
     * Runs `$work` with `$arguments` now when no transaction is open, else after the outermost commit. The arguments
     * are taken as they are now: pass values (arrays, ids, strings), not state that may change until the commit.
     */
    public function runAfterCommit(callable $work, mixed ...$arguments): void
    {
        if (!EntityManagerFactory::getInstance()->getConnection()->isTransactionActive()) {
            $work(...$arguments);
            return;
        }
        $this->pendingWork[] = DriveAfterCommitWork::create($work, $arguments);
    }

    /**
     * Runs the waiting work (after the outermost commit). One failing piece does not stop the others: what it should
     * have deleted stays marked in the database, and the maintenance sweeps it again.
     */
    public function runPending(): void
    {
        while ($this->pendingWork !== []) {
            $driveAfterCommitWork = array_shift($this->pendingWork);
            try {
                $driveAfterCommitWork->run();
            } catch (Throwable $throwable) {
                /** @var IssuesLogService $issuesLogService */
                $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
                $issuesLogService->logThrowable($throwable, LogLevel::WARNING, ['step' => 'drive work after the commit (the maintenance redoes it)']);
            }
        }
    }

    /** Drops the waiting work (the transaction rolled back) */
    public function discardPending(): void
    {
        $this->pendingWork = [];
    }

    public function hasPending(): bool
    {
        return $this->pendingWork !== [];
    }

    /** How much work waits for the commit */
    public function countPending(): int
    {
        return count($this->pendingWork);
    }

    /**
     * Drops the work registered after the first `$pendingWorkCountBefore` pieces (a transaction that began with that
     * many waiting rolled back); the work of before stays.
     */
    public function discardPendingRegisteredAfter(int $pendingWorkCountBefore): void
    {
        $this->pendingWork = array_slice($this->pendingWork, 0, max(0, $pendingWorkCountBefore));
    }

    /**
     * What waits for the commit, for a log line or an error: each piece named by {@see DriveAfterCommitWork::describe()}
     * (e.g. `DriveBlobsService::purgeBlob`), in the order of registration.
     *
     * @return string[]
     */
    public function describePending(): array
    {
        return array_map(static fn (DriveAfterCommitWork $driveAfterCommitWork): string => $driveAfterCommitWork->describe(), $this->pendingWork);
    }

    public function resetWorkerStateForNewJob(): void
    {
        $this->pendingWork = [];
    }

    public function reset(): void
    {
        $this->resetWorkerStateForNewJob();
    }
}

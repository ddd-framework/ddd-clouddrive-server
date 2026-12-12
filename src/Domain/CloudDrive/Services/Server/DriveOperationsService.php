<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Symfony\Messenger\WorkerStateReset;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueLeaseLostException;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperation;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperationClaim;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperations;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveRunningOperation;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveStoredOperation;
use DDD\Domain\CloudDrive\Repo\DB\Server\Operations\DBDriveOperationModel;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * The operation records (docs/api.md 4.2): one per (host deployment, operation key). A call takes the key with a RUNNING
 * record, a lease and a lease token (committed before the work starts); the work's own transaction turns it DONE with
 * the response status and the ids of the result, and a failed run gives it back, both only while the lease token is
 * still the caller's (a takeover after an expired lease sets a new one). A long operation extends its lease between
 * steps ({@see extendCurrentLease()}) on a connection of its own, so other processes see it while the work's
 * transaction is still open. Kept `retentionDays` (7), then deleted by the maintenance.
 *
 * @method DriveOperation find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveOperations findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveOperationsService extends EntitiesService implements WorkerStateResetterInterface
{
    public const string DEFAULT_ENTITY_CLASS = DriveOperation::class;

    /** The key was taken now: run the work */
    public const string CLAIM_TAKEN = 'TAKEN';

    /** The key is done with the same request: replay the stored result */
    public const string CLAIM_DONE = 'DONE';

    /** Another process runs the key, its lease holds */
    public const string CLAIM_RUNNING = 'RUNNING';

    /** The key was used with another request */
    public const string CLAIM_MISMATCH = 'MISMATCH';

    /** Seconds between two extensions of the current lease (a long loop asks often, the database is told rarely) */
    public const int LEASE_EXTENSION_INTERVAL_SECONDS = 30;

    /** The request's running operation (host, key, lease token) */
    protected ?DriveRunningOperation $currentOperation = null;

    protected ?int $currentLeaseExtendedAt = null;

    /** Whether the request's running operation stored its result with its work already ({@see completeCurrentOperationAndCommit()}) */
    protected bool $isCurrentOperationCompleted = false;

    protected ?Connection $leaseConnection = null;

    /** The database scope key (scope and generation) the lease connection was opened for; null = no scope */
    protected ?string $leaseConnectionScopeKey = null;

    /**
     * Takes the key for this call (outside any transaction: the RUNNING record commits at once), or answers why not.
     * A RUNNING record whose lease ran out is taken over. For DONE the claim carries the stored result, for TAKEN the
     * lease token.
     */
    public function claimOperation(string $hostId, string $operationKey, string $requestHash): DriveOperationClaim
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveOperationModel::getTableName();
        $leaseSeconds = $this->getLeaseSeconds();
        $retentionDays = $this->getRetentionDays();
        $leaseToken = bin2hex(random_bytes(16));
        $insertedId = $connection->fetchOne(
            'INSERT INTO "' . $tableName . '" ("operationKey", "hostId", "requestHash", "state", "leaseToken", "leaseExpiresAt", "expiresAt", "created", "updated")
             VALUES (?, ?, ?, ?, ?, NOW() + make_interval(secs => ?), NOW() + make_interval(days => ?), NOW(), NOW())
             ON CONFLICT ("hostId", "operationKey") DO NOTHING RETURNING "id"',
            [$operationKey, $hostId, $requestHash, DriveOperation::STATE_RUNNING, $leaseToken, $leaseSeconds, $retentionDays]
        );
        if ($insertedId !== false) {
            return DriveOperationClaim::create(self::CLAIM_TAKEN, null, $leaseToken);
        }
        $row = $connection->fetchAssociative(
            'SELECT *, ("leaseExpiresAt" < NOW()) AS "isLeaseExpired" FROM "' . $tableName . '" WHERE "hostId" = ? AND "operationKey" = ?',
            [$hostId, $operationKey]
        );
        if ($row === false) {
            // deleted between the two statements (a failed run gave the key back): try once more
            return $this->claimOperation($hostId, $operationKey, $requestHash);
        }
        if (!hash_equals((string)$row['requestHash'], $requestHash)) {
            return DriveOperationClaim::create(self::CLAIM_MISMATCH);
        }
        if ($row['state'] === DriveOperation::STATE_DONE) {
            return DriveOperationClaim::create(self::CLAIM_DONE, DriveStoredOperation::fromRow($row));
        }
        if (!$row['isLeaseExpired']) {
            return DriveOperationClaim::create(self::CLAIM_RUNNING);
        }
        $takenOver = $connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "leaseToken" = ?, "leaseExpiresAt" = NOW() + make_interval(secs => ?), "updated" = NOW()
             WHERE "id" = ? AND "state" = ? AND "leaseExpiresAt" < NOW()',
            [$leaseToken, $leaseSeconds, (int)$row['id'], DriveOperation::STATE_RUNNING]
        );
        return $takenOver > 0 ? DriveOperationClaim::create(self::CLAIM_TAKEN, null, $leaseToken) : DriveOperationClaim::create(self::CLAIM_RUNNING);
    }

    /** The request's running operation, whose lease {@see extendCurrentLease()} extends */
    public function startCurrentOperation(DriveRunningOperation $driveRunningOperation): void
    {
        $this->currentOperation = $driveRunningOperation;
        $this->currentLeaseExtendedAt = null;
        $this->isCurrentOperationCompleted = false;
    }

    /**
     * Stores the result of the request's running operation in its work's transaction ({@see completeOperation()}) and
     * commits both now, before the answer, then runs the work queued for after the commit: for a call that waits for
     * what another process does with its work (K11, F5, F7 with `scanWaitSeconds` wait for the ingest job, which the
     * consumer sees only once committed). From here the key is DONE: a wait that fails, or a process that dies while
     * it waits, leaves it DONE, and a retry replays the stored result instead of running the work again. Without a
     * running operation it only commits.
     *
     * @param array<string, mixed> $resultIds the ids of the answer, as {@see DriveRequestSubscriber::extractResultIds()} reads them
     * @throws \RuntimeException the lease is no longer the caller's (the work is rolled back by the caller's error path)
     */
    public function completeCurrentOperationAndCommit(int $responseStatus, array $resultIds): void
    {
        if ($this->currentOperation !== null && !$this->isCurrentOperationCompleted) {
            $this->completeOperation(
                $this->currentOperation->hostId,
                $this->currentOperation->operationKey,
                $this->currentOperation->leaseToken,
                $responseStatus,
                $this->currentOperation->resultKind,
                $resultIds
            );
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->commit();
        }
        if ($this->currentOperation !== null) {
            $this->isCurrentOperationCompleted = true;
        }
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        $driveAfterCommitService->runPending();
    }

    /** Whether the request's running operation stored its result with its work already ({@see completeCurrentOperationAndCommit()}) */
    public function isCurrentOperationCompleted(): bool
    {
        return $this->isCurrentOperationCompleted;
    }

    public function endCurrentOperation(): void
    {
        $this->currentOperation = null;
        $this->currentLeaseExtendedAt = null;
        $this->isCurrentOperationCompleted = false;
    }

    /**
     * Extends the lease of the request's running operation (none: nothing to do), at most every
     * {@see LEASE_EXTENSION_INTERVAL_SECONDS}. Long operations call it between their steps (H2, K8, I10, F5 with
     * `scanWaitSeconds`). The statement runs on a connection of its own and commits at once: the work's transaction is
     * still open, and inside it the new lease would stay invisible to the process that asks whether it ran out.
     */
    public function extendCurrentLease(): void
    {
        if ($this->currentOperation === null) {
            return;
        }
        if ($this->currentLeaseExtendedAt !== null && time() - $this->currentLeaseExtendedAt < self::LEASE_EXTENSION_INTERVAL_SECONDS) {
            return;
        }
        $this->getLeaseConnection()->executeStatement(
            'UPDATE "' . DBDriveOperationModel::getTableName() . '" SET "leaseExpiresAt" = NOW() + make_interval(secs => ?)
             WHERE "hostId" = ? AND "operationKey" = ? AND "leaseToken" = ? AND "state" = ?',
            [$this->getLeaseSeconds(), $this->currentOperation->hostId, $this->currentOperation->operationKey, $this->currentOperation->leaseToken, DriveOperation::STATE_RUNNING]
        );
        $this->currentLeaseExtendedAt = time();
    }

    /**
     * Marks the key DONE inside the work's transaction: the result is stored exactly when the work commits. Only the
     * holder of the lease token may: after a takeover the old holder's work fails here and its transaction rolls back.
     *
     * @param array<string, mixed> $resultIds ids and per-item results, never entity images
     * @throws \RuntimeException the lease is no longer the caller's
     */
    public function completeOperation(string $hostId, string $operationKey, string $leaseToken, int $responseStatus, string $resultKind, array $resultIds): void
    {
        $updatedRows = EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveOperationModel::getTableName() . '" SET "state" = ?, "responseStatus" = ?, "resultKind" = ?, "resultIds" = ?, "leaseToken" = NULL, "updated" = NOW()
             WHERE "hostId" = ? AND "operationKey" = ? AND "leaseToken" = ? AND "state" = ?',
            [DriveOperation::STATE_DONE, $responseStatus, $resultKind, json_encode($resultIds, JSON_THROW_ON_ERROR), $hostId, $operationKey, $leaseToken, DriveOperation::STATE_RUNNING]
        );
        if ($updatedRows === 0) {
            throw new \RuntimeException(sprintf('The lease of operation key "%s" was taken over; this run is rolled back.', $operationKey));
        }
    }

    /** Gives a RUNNING key back after a failed run (its transaction rolled back), only while its lease token holds */
    public function releaseOperation(string $hostId, string $operationKey, string $leaseToken): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'DELETE FROM "' . DBDriveOperationModel::getTableName() . '" WHERE "hostId" = ? AND "operationKey" = ? AND "leaseToken" = ? AND "state" = ?',
            [$hostId, $operationKey, $leaseToken, DriveOperation::STATE_RUNNING]
        );
    }

    /**
     * {@see extendCurrentLease()} for code without the service at hand (the long loops of H2, K8, I10, F5). These are
     * the progress points of long work, so inside a queue job they also fence the job's queue lease
     * ({@see DriveQueueConsumerService::assertCurrentLeaseIsLive()}): a job whose lease was taken over stops here,
     * before it writes what its long step found. A no-op for the queue lease outside a job.
     *
     * @throws DriveQueueLeaseLostException
     */
    public static function extendLeaseOfCurrentOperation(): void
    {
        DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive('the next step of long work');
        /** @var DriveOperationsService $driveOperationsService */
        $driveOperationsService = DDDService::instance()->getService(self::class);
        $driveOperationsService->extendCurrentLease();
    }

    /** A connection beside the work's (same parameters): its statements commit at once */
    protected function getLeaseConnection(): Connection
    {
        $activeScopeKey = EntityManagerFactory::getActiveScopeKey();
        if ($this->leaseConnection !== null && $this->leaseConnectionScopeKey !== $activeScopeKey) {
            // opened for another database scope or generation (another tenant): never used for this one
            $this->closeLeaseConnection();
        }
        if ($this->leaseConnection === null) {
            $workConnection = EntityManagerFactory::getInstance()->getConnection();
            $this->leaseConnection = DriverManager::getConnection($workConnection->getParams(), $workConnection->getConfiguration());
            $this->leaseConnectionScopeKey = $activeScopeKey;
        }
        return $this->leaseConnection;
    }

    protected function closeLeaseConnection(): void
    {
        try {
            $this->leaseConnection?->close();
        } finally {
            $this->leaseConnection = null;
            $this->leaseConnectionScopeKey = null;
        }
    }

    /**
     * A new job (and every switch of the database scope, {@see WorkerStateReset}): no running operation, no lease
     * connection of the previous job's database.
     */
    public function resetWorkerStateForNewJob(): void
    {
        $this->currentOperation = null;
        $this->currentLeaseExtendedAt = null;
        $this->isCurrentOperationCompleted = false;
        $this->closeLeaseConnection();
    }

    /** Deletes records past `expiresAt`; answers how many */
    public function deleteExpiredOperations(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'DELETE FROM "' . DBDriveOperationModel::getTableName() . '" WHERE "expiresAt" < NOW()'
        );
    }

    public function getLeaseSeconds(): int
    {
        return max(1, (int)(DriveServerSettings::get('settings.operations.leaseSeconds') ?? 300));
    }

    public function getRetentionDays(): int
    {
        return max(1, (int)(DriveServerSettings::get('settings.operations.retentionDays') ?? 7));
    }
}

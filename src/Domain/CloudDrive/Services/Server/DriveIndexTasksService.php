<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent as ClientDriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskCounts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTasks;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTasks;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use Doctrine\DBAL\Connection;

/**
 * The tasks of the content index (plan 14 › Tasks and jobs). A change writes its task in its own transaction
 * ({@see writeTaskForChangeEvent()}, called where the change appends its feed event); a task row exists while work
 * is owed, one per space, node and scope. A new row (or a FAILED one taken up again) dispatches its job on
 * `drive_index`; a row that is PENDING or RUNNING only raises `changeCount` (the running job sees it and runs again).
 * Nothing is written while the tenant's content index is off, under a READ_ONLY credential, or while the table is
 * missing (code before schema): every change then runs as before.
 *
 * @method DriveIndexTask find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveIndexTasks findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 * @method DBDriveIndexTask getEntityRepoClassInstance()
 * @method DBDriveIndexTasks getEntitySetRepoClassInstance()
 */
class DriveIndexTasksService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveIndexTask::class;

    /** The change events that owe their node a task; the others (accesses, a prepared transfer) owe none */
    public const array NODE_TASK_EVENT_TYPES = [
        ClientDriveChangeEvent::EVENT_CREATED, ClientDriveChangeEvent::EVENT_VERSIONED, ClientDriveChangeEvent::EVENT_RELEASED,
        ClientDriveChangeEvent::EVENT_BLOCKED, ClientDriveChangeEvent::EVENT_MOVED, ClientDriveChangeEvent::EVENT_RENAMED,
        ClientDriveChangeEvent::EVENT_METADATA, ClientDriveChangeEvent::EVENT_TRASHED, ClientDriveChangeEvent::EVENT_RESTORED,
        ClientDriveChangeEvent::EVENT_PURGED, ClientDriveChangeEvent::EVENT_COPIED_IN, ClientDriveChangeEvent::EVENT_VERSION_TRASHED,
        ClientDriveChangeEvent::EVENT_VERSION_RESTORED, ClientDriveChangeEvent::EVENT_VERSION_PURGED,
    ];

    /** Rows of one fan-out statement (the files below a folder, of a blob, of a space) */
    public const int FAN_OUT_BATCH_SIZE = 5000;

    /**
     * The task a change owes (a node or its space), in the change's transaction. Does nothing while the content index
     * is off for the tenant, under a READ_ONLY credential, or without the task table.
     */
    public function writeTaskForChangeEvent(ClientDriveChangeEvent $driveChangeEvent): void
    {
        $eventType = (string)$driveChangeEvent->eventType;
        $driveSpaceId = (int)$driveChangeEvent->driveSpaceId;
        if ($eventType === ClientDriveChangeEvent::EVENT_SPACE_ERASED) {
            $this->writeTask($driveSpaceId, 0, DriveIndexTask::SCOPE_SPACE);
            return;
        }
        if (!in_array($eventType, self::NODE_TASK_EVENT_TYPES, true) || (int)$driveChangeEvent->driveNodeId <= 0) {
            return;
        }
        $this->writeTask($driveSpaceId, (int)$driveChangeEvent->driveNodeId, DriveIndexTask::SCOPE_NODE);
    }

    /**
     * Writes (or raises) one task and dispatches its job when the row is new or was FAILED; false when nothing was
     * written (index off, read-only, no table).
     */
    public function writeTask(int $driveSpaceId, int $driveNodeId, string $scope = DriveIndexTask::SCOPE_NODE): bool
    {
        if ($driveSpaceId <= 0 || !$this->isTaskWritingAllowed()) {
            return false;
        }
        $this->upsertTask($driveSpaceId, $driveNodeId, $scope);
        return true;
    }

    /** The row of a task, inserted or raised, and its job when the row is new or was FAILED (no checks) */
    protected function upsertTask(int $driveSpaceId, int $driveNodeId, string $scope = DriveIndexTask::SCOPE_NODE): void
    {
        $connection = $this->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $insertedTaskId = $connection->fetchOne(
            'INSERT INTO "' . $tableName . '" ("driveSpaceId", "driveNodeId", "scope", "state", "changeCount", "attempts", "created", "updated") '
            . 'VALUES (?, ?, ?, ?, 1, 0, now(), now()) ON CONFLICT ("driveSpaceId", "driveNodeId", "scope") DO NOTHING RETURNING "id"',
            [$driveSpaceId, $driveNodeId, $scope, DriveIndexTask::STATE_PENDING]
        );
        if ($insertedTaskId !== false) {
            $this->dispatchTask((int)$insertedTaskId);
            return;
        }
        $raisedTask = $connection->fetchAssociative(
            'UPDATE "' . $tableName . '" AS "task" SET "changeCount" = "task"."changeCount" + 1, "updated" = now(), '
            . '"state" = CASE WHEN "task"."state" = ? THEN ? ELSE "task"."state" END, '
            . '"attempts" = CASE WHEN "task"."state" = ? THEN 0 ELSE "task"."attempts" END '
            . 'FROM (SELECT "id", "state" AS "previousState" FROM "' . $tableName . '" WHERE "driveSpaceId" = ? AND "driveNodeId" = ? AND "scope" = ? FOR UPDATE) AS "previous" '
            . 'WHERE "task"."id" = "previous"."id" RETURNING "task"."id", "previous"."previousState"',
            [DriveIndexTask::STATE_FAILED, DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_FAILED, $driveSpaceId, $driveNodeId, $scope]
        );
        if (is_array($raisedTask) && $raisedTask['previousState'] === DriveIndexTask::STATE_FAILED) {
            $this->dispatchTask((int)$raisedTask['id']);
        }
    }

    /** NODE tasks for every file (not trashed) below a folder, in batches; the number of files */
    public function writeTasksForFilesBelowFolder(int $driveSpaceId, int $folderNodeId): int
    {
        $nodeTableName = DBDriveNodeModel::getTableName();
        return $this->writeTasksForNodeIdsOfQuery(
            'WITH RECURSIVE "below" AS (SELECT "id", "nodeType" FROM "' . $nodeTableName . '" WHERE "parentNodeId" = ? AND "driveSpaceId" = ? '
            . 'UNION ALL SELECT "child"."id", "child"."nodeType" FROM "' . $nodeTableName . '" AS "child" JOIN "below" ON "child"."parentNodeId" = "below"."id") '
            . 'SELECT "id" FROM "below" WHERE "nodeType" = ? AND "id" > ? ORDER BY "id" LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [$folderNodeId, $driveSpaceId, DriveNode::NODE_TYPE_FILE],
            $driveSpaceId
        );
    }

    /** NODE tasks for every file of a space (a rebuild, the reconcile run); the number of files */
    public function writeTasksForFilesOfSpace(int $driveSpaceId): int
    {
        return $this->writeTasksForNodeIdsOfQuery(
            'SELECT "id" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "driveSpaceId" = ? AND "nodeType" = ? AND "trashedAt" IS NULL AND "id" > ? ORDER BY "id" LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [$driveSpaceId, DriveNode::NODE_TYPE_FILE],
            $driveSpaceId
        );
    }

    /** NODE tasks for every file whose current version holds the blob (its text is ready, it was blocked); the count */
    public function writeTasksForFilesOfBlob(int $driveBlobId): int
    {
        if (!$this->isTaskWritingAllowed()) {
            return 0;
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT "node"."id", "node"."driveSpaceId" FROM "' . DBDriveNodeModel::getTableName() . '" AS "node" '
            . 'JOIN "' . DBDriveFileVersionModel::getTableName() . '" AS "version" ON "version"."id" = "node"."currentVersionId" '
            . 'WHERE "version"."driveBlobId" = ? LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [$driveBlobId]
        );
        foreach ($rows as $row) {
            $this->upsertTask((int)$row['driveSpaceId'], (int)$row['id']);
        }
        return count($rows);
    }

    /**
     * Marks a task RUNNING and answers it with the change count it starts from; null when it is gone (done meanwhile).
     */
    public function claimTask(int $driveIndexTaskId): ?DriveIndexTask
    {
        $row = $this->getConnection()->fetchAssociative(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "updated" = now() WHERE "id" = ? '
            . 'RETURNING "id", "driveSpaceId", "driveNodeId", "scope", "changeCount", "attempts"',
            [DriveIndexTask::STATE_RUNNING, $driveIndexTaskId]
        );
        if (!is_array($row)) {
            return null;
        }
        $driveIndexTask = new DriveIndexTask();
        $driveIndexTask->id = (int)$row['id'];
        $driveIndexTask->driveSpaceId = (int)$row['driveSpaceId'];
        $driveIndexTask->driveNodeId = (int)$row['driveNodeId'];
        $driveIndexTask->scope = (string)$row['scope'];
        $driveIndexTask->changeCount = (int)$row['changeCount'];
        $driveIndexTask->attempts = (int)$row['attempts'];
        $driveIndexTask->state = DriveIndexTask::STATE_RUNNING;
        return $driveIndexTask;
    }

    /**
     * Ends a task: deleted when no change came in meanwhile, else PENDING again with a new job (the job read an older
     * state). True when the row was deleted.
     */
    public function finishTask(DriveIndexTask $driveIndexTask): bool
    {
        $tableName = DBDriveIndexTaskModel::getTableName();
        $deletedCount = $this->getConnection()->executeStatement(
            'DELETE FROM "' . $tableName . '" WHERE "id" = ? AND "changeCount" = ?',
            [(int)$driveIndexTask->id, (int)$driveIndexTask->changeCount]
        );
        if ($deletedCount === 1) {
            return true;
        }
        $updatedCount = $this->getConnection()->executeStatement(
            'UPDATE "' . $tableName . '" SET "state" = ?, "attempts" = 0, "updated" = now() WHERE "id" = ?',
            [DriveIndexTask::STATE_PENDING, (int)$driveIndexTask->id]
        );
        if ($updatedCount === 1) {
            $this->dispatchTask((int)$driveIndexTask->id);
        }
        return false;
    }

    /**
     * Queues a running task again behind the other jobs: a file indexed in slices
     * (`contentIndex.maxPassagesPerTaskRun`) whose next slice is owed. PENDING with its attempts reset (the slice made
     * progress), the change count kept, and a new job at the end of `drive_index`; false (no job) when the row is gone
     * or no longer RUNNING (another job of the same task already queued it).
     */
    public function requeueTask(DriveIndexTask $driveIndexTask): bool
    {
        $updatedCount = $this->getConnection()->executeStatement(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "attempts" = 0, "updated" = now() WHERE "id" = ? AND "state" = ?',
            [DriveIndexTask::STATE_PENDING, (int)$driveIndexTask->id, DriveIndexTask::STATE_RUNNING]
        );
        if ($updatedCount !== 1) {
            return false;
        }
        $this->dispatchTask((int)$driveIndexTask->id);
        return true;
    }

    /**
     * Records a failed attempt; FAILED after `taskMaxAttempts` (true: give up, the reconcile run takes it up again),
     * else PENDING (false: the queue retries).
     */
    public function recordFailedAttempt(DriveIndexTask $driveIndexTask, string $errorCode, int $maxAttempts): bool
    {
        $attempts = (int)$driveIndexTask->attempts + 1;
        $isGivenUp = $attempts >= $maxAttempts;
        $this->getConnection()->executeStatement(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "attempts" = ?, "lastErrorCode" = ?, "updated" = now() WHERE "id" = ?',
            [$isGivenUp ? DriveIndexTask::STATE_FAILED : DriveIndexTask::STATE_PENDING, $attempts, mb_substr($errorCode, 0, 255), (int)$driveIndexTask->id]
        );
        return $isGivenUp;
    }

    /**
     * Dispatches again the PENDING tasks untouched for `$staleMinutes` and the RUNNING ones of a worker that died
     * (lost jobs); with `$includeFailed` the FAILED ones too (the reconcile run). The number dispatched.
     */
    public function dispatchStaleTasks(int $staleMinutes, bool $includeFailed = false, int $limit = 1000): int
    {
        if (!$this->isTaskTablePresent()) {
            return 0;
        }
        $states = [DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_RUNNING];
        if ($includeFailed) {
            $states[] = DriveIndexTask::STATE_FAILED;
        }
        $taskIds = $this->getConnection()->fetchFirstColumn(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "attempts" = CASE WHEN "state" = ? THEN 0 ELSE "attempts" END, "updated" = now() '
            . 'WHERE "id" IN (SELECT "id" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "state" = ANY(CAST(? AS text[])) '
            . 'AND ("state" = ? OR "updated" < now() - make_interval(mins => ?)) ORDER BY "id" LIMIT ' . max(1, $limit) . ') RETURNING "id"',
            [DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_FAILED, '{' . implode(',', $states) . '}', $includeFailed ? DriveIndexTask::STATE_FAILED : '-', $staleMinutes]
        );
        foreach ($taskIds as $taskId) {
            $this->dispatchTask((int)$taskId);
        }
        return count($taskIds);
    }

    /** The task rows by state and the age of the oldest (the status of the content index) */
    public function countTasks(): DriveIndexTaskCounts
    {
        $driveIndexTaskCounts = new DriveIndexTaskCounts();
        if (!$this->isTaskTablePresent()) {
            $driveIndexTaskCounts->isTablePresent = false;
            return $driveIndexTaskCounts;
        }
        foreach ($this->getConnection()->fetchAllAssociative('SELECT "state", count(*) AS "taskCount", EXTRACT(EPOCH FROM now() - min("created"))::bigint AS "oldestAgeSeconds" FROM "' . DBDriveIndexTaskModel::getTableName() . '" GROUP BY "state"') as $row) {
            match ((string)$row['state']) {
                DriveIndexTask::STATE_PENDING => $driveIndexTaskCounts->pendingCount = (int)$row['taskCount'],
                DriveIndexTask::STATE_RUNNING => $driveIndexTaskCounts->runningCount = (int)$row['taskCount'],
                DriveIndexTask::STATE_FAILED => $driveIndexTaskCounts->failedCount = (int)$row['taskCount'],
                default => null,
            };
            $driveIndexTaskCounts->oldestAgeSeconds = max($driveIndexTaskCounts->oldestAgeSeconds, (int)$row['oldestAgeSeconds']);
        }
        return $driveIndexTaskCounts;
    }

    /** Whether a change may write a task now: the tenant's index on, a writing credential, the table present */
    public function isTaskWritingAllowed(): bool
    {
        if (!DriveContentIndexSettings::fromConfig()->isActive()) {
            return false;
        }
        if (!DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
            return false;
        }
        return $this->isTaskTablePresent();
    }

    /** Whether the tenant's database has the task table (code before schema: without it nothing is written) */
    public function isTaskTablePresent(): bool
    {
        return (bool)$this->getConnection()->fetchOne('SELECT pg_catalog.to_regclass(?) IS NOT NULL', ['"' . DBDriveIndexTaskModel::getTableName() . '"']);
    }

    protected function dispatchTask(int $driveIndexTaskId): void
    {
        (new DriveIndexTaskMessage($driveIndexTaskId))->dispatch();
    }

    /**
     * @param array<int, mixed> $parameters the query's parameters before the id cursor
     */
    protected function writeTasksForNodeIdsOfQuery(string $nodeIdSql, array $parameters, int $driveSpaceId): int
    {
        if (!$this->isTaskWritingAllowed()) {
            return 0;
        }
        $writtenCount = 0;
        $afterNodeId = 0;
        do {
            $nodeIds = $this->getConnection()->fetchFirstColumn($nodeIdSql, [...$parameters, $afterNodeId]);
            foreach ($nodeIds as $nodeId) {
                $this->upsertTask($driveSpaceId, (int)$nodeId);
                $afterNodeId = (int)$nodeId;
            }
            $writtenCount += count($nodeIds);
        } while (count($nodeIds) === self::FAN_OUT_BATCH_SIZE);
        return $writtenCount;
    }

    protected function getConnection(): Connection
    {
        return EntityManagerFactory::getInstance()->getConnection();
    }
}

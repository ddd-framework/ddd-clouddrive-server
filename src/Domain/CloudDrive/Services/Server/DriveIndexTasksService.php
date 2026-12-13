<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use Throwable;
use Doctrine\DBAL\Types\Types;
use DateTimeZone;
use DateTimeImmutable;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQueueCompaction;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskHandler;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent as ClientDriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexFailedTaskRetries;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskCounts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPendingFileCounts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskFailureCount;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskFailureCounts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTasks;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTasks;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use Doctrine\DBAL\Connection;
use DDD\Infrastructure\Services\DDDService;

/**
 * The tasks of the content index (plan 14 › Tasks and jobs). A change writes its task in its own transaction
 * ({@see writeTaskForChangeEvent()}, called where the change appends its feed event); a task row exists while work
 * is owed, one per space, node and scope. A new row (or a FAILED one taken up again) dispatches its job on
 * `drive_index`; a row that is PENDING or RUNNING only raises `changeCount` (the running job sees it and runs again).
 * Nothing is written while the tenant's content index is off, under a READ_ONLY credential, or while the table is
 * missing (code before schema): every change then runs as before.
 *
 * Every task carries a `priority` (a change {@see DriveIndexTask::PRIORITY_CHANGE}, a backfill
 * {@see DriveIndexTask::PRIORITY_BACKFILL}; a raise keeps the higher one) and a job takes the most urgent waiting task
 * ({@see claimNextTask()}). Without the column (code before schema) the rows are written and claimed as before.
 *
 * @method DriveIndexTask find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveIndexTasks findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 * @method DBDriveIndexTask getEntityRepoClassInstance()
 * @method DBDriveIndexTasks getEntitySetRepoClassInstance()
 */
class DriveIndexTasksService extends EntitiesService
{
    /** Undelivered `drive_index` jobs read per query of the queue scan, and task states per query */
    public const int QUEUE_SCAN_BATCH = 5000;

    /** Jobs deleted per statement of the queue compaction */
    public const int QUEUE_COMPACTION_DELETE_BATCH = 1000;

    /** Deletions of one compaction at most (the next maintenance run goes on) */
    public const int QUEUE_COMPACTION_DEFAULT_LIMIT = 100000;

    /** A job younger than this is never deleted by the compaction: its task's transaction may not be committed yet */
    public const int QUEUE_COMPACTION_SETTLING_SECONDS = 60;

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
     * written (index off, read-only, no table). `$priority`: a change by default, {@see DriveIndexTask::PRIORITY_BACKFILL}
     * for work over many files.
     */
    public function writeTask(int $driveSpaceId, int $driveNodeId, string $scope = DriveIndexTask::SCOPE_NODE, int $priority = DriveIndexTask::PRIORITY_CHANGE): bool
    {
        if ($driveSpaceId <= 0 || !$this->isTaskWritingAllowed()) {
            return false;
        }
        $this->upsertTask($driveSpaceId, $driveNodeId, $scope, $priority, $this->isPriorityColumnPresent());
        return true;
    }

    /**
     * The task of the meaning vectors a file's task left owed (scope `CONTENT`), {@see DriveIndexTask::CONTENT_PRIORITY_OFFSET}
     * below `$ownerTaskPriority`; raised when it waits already. False when nothing was written.
     */
    public function writeContentTask(int $driveSpaceId, int $driveNodeId, int $ownerTaskPriority): bool
    {
        return $this->writeTask($driveSpaceId, $driveNodeId, DriveIndexTask::SCOPE_CONTENT, $ownerTaskPriority - DriveIndexTask::CONTENT_PRIORITY_OFFSET);
    }

    /**
     * The row of a task, inserted or raised (its priority the higher of both), and its job when the row is new or was
     * FAILED (no checks). Without the priority column the row is written without it, as before.
     */
    protected function upsertTask(int $driveSpaceId, int $driveNodeId, string $scope = DriveIndexTask::SCOPE_NODE, int $priority = DriveIndexTask::PRIORITY_CHANGE, bool $isPriorityColumnPresent = false): void
    {
        $connection = $this->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $insertedTaskId = $isPriorityColumnPresent
            ? $connection->fetchOne(
                'INSERT INTO "' . $tableName . '" ("driveSpaceId", "driveNodeId", "scope", "state", "changeCount", "attempts", "priority", "created", "updated") '
                . 'VALUES (?, ?, ?, ?, 1, 0, ?, now(), now()) ON CONFLICT ("driveSpaceId", "driveNodeId", "scope") DO NOTHING RETURNING "id"',
                [$driveSpaceId, $driveNodeId, $scope, DriveIndexTask::STATE_PENDING, $priority]
            )
            : $connection->fetchOne(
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
            . ($isPriorityColumnPresent ? '"priority" = GREATEST("task"."priority", ' . $priority . '), ' : '')
            . '"state" = CASE WHEN "task"."state" = ? THEN ? ELSE "task"."state" END, '
            . '"attempts" = CASE WHEN "task"."state" = ? THEN 0 ELSE "task"."attempts" END, '
            // a change takes a FAILED task up again from the start: the maintenance's retries count anew
            . '"lastErrorCode" = CASE WHEN "task"."state" = ? THEN NULL ELSE "task"."lastErrorCode" END '
            . 'FROM (SELECT "id", "state" AS "previousState" FROM "' . $tableName . '" WHERE "driveSpaceId" = ? AND "driveNodeId" = ? AND "scope" = ? FOR UPDATE) AS "previous" '
            . 'WHERE "task"."id" = "previous"."id" RETURNING "task"."id", "previous"."previousState"',
            [DriveIndexTask::STATE_FAILED, DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_FAILED, DriveIndexTask::STATE_FAILED, $driveSpaceId, $driveNodeId, $scope]
        );
        if (is_array($raisedTask) && $raisedTask['previousState'] === DriveIndexTask::STATE_FAILED) {
            $this->dispatchTask((int)$raisedTask['id']);
        }
    }

    /**
     * NODE tasks for every file (not trashed) below a folder, in batches, at `$priority` (the folder task's: a moved or
     * renamed folder is a change); the number of files
     */
    public function writeTasksForFilesBelowFolder(int $driveSpaceId, int $folderNodeId, int $priority = DriveIndexTask::PRIORITY_CHANGE): int
    {
        $nodeTableName = DBDriveNodeModel::getTableName();
        return $this->writeTasksForNodeIdsOfQuery(
            'WITH RECURSIVE "below" AS (SELECT "id", "nodeType" FROM "' . $nodeTableName . '" WHERE "parentNodeId" = ? AND "driveSpaceId" = ? '
            . 'UNION ALL SELECT "child"."id", "child"."nodeType" FROM "' . $nodeTableName . '" AS "child" JOIN "below" ON "child"."parentNodeId" = "below"."id") '
            . 'SELECT "id" FROM "below" WHERE "nodeType" = ? AND "id" > ? ORDER BY "id" LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [$folderNodeId, $driveSpaceId, DriveNode::NODE_TYPE_FILE],
            $driveSpaceId,
            $priority
        );
    }

    /** NODE tasks for every file of a space (a rebuild, the reconcile run) at `$priority`; the number of files */
    public function writeTasksForFilesOfSpace(int $driveSpaceId, int $priority = DriveIndexTask::PRIORITY_BACKFILL): int
    {
        return $this->writeTasksForNodeIdsOfQuery(
            'SELECT "id" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "driveSpaceId" = ? AND "nodeType" = ? AND "trashedAt" IS NULL AND "id" > ? ORDER BY "id" LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [$driveSpaceId, DriveNode::NODE_TYPE_FILE],
            $driveSpaceId,
            $priority
        );
    }

    /**
     * NODE tasks for every file whose current version holds the blob (its text is ready, its caption came, it was
     * blocked); the count. `$priority` null: a file changed within `contentIndex.freshHours` gets a change's priority,
     * any other a backfill's. A text (OCR included) and a caption pass {@see DriveIndexTask::PRIORITY_CHANGE}: what is
     * new about a file is indexed ahead of the backfill.
     */
    public function writeTasksForFilesOfBlob(int $driveBlobId, ?int $priority = null): int
    {
        if (!$this->isTaskWritingAllowed()) {
            return 0;
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT "node"."id", "node"."driveSpaceId", COALESCE("node"."updated", "node"."created") >= now() - make_interval(hours => ?) AS "isFresh" '
            . 'FROM "' . DBDriveNodeModel::getTableName() . '" AS "node" '
            . 'JOIN "' . DBDriveFileVersionModel::getTableName() . '" AS "version" ON "version"."id" = "node"."currentVersionId" '
            . 'WHERE "version"."driveBlobId" = ? LIMIT ' . self::FAN_OUT_BATCH_SIZE,
            [DriveContentIndexSettings::fromConfig()->freshHours, $driveBlobId]
        );
        $isPriorityColumnPresent = $this->isPriorityColumnPresent();
        foreach ($rows as $row) {
            $this->upsertTask((int)$row['driveSpaceId'], (int)$row['id'], DriveIndexTask::SCOPE_NODE, $priority ?? ((bool)$row['isFresh'] ? DriveIndexTask::PRIORITY_CHANGE : DriveIndexTask::PRIORITY_BACKFILL), $isPriorityColumnPresent);
        }
        return count($rows);
    }

    /**
     * The ids of the waiting tasks that are due (PENDING, never failed, not put back with a back-off: a failed one keeps
     * its back-off) of `$driveNodeIds` and, with the priority column, of every task of at least `$minPriority`: the work
     * `app:drive:index:reindex --now` runs itself, highest priority first. `$isBackOffOfNamedNodesIgnored`: the PENDING
     * tasks of `$driveNodeIds` whatever their attempts and back-off (an operator named them to run now).
     *
     * @param int[] $driveNodeIds
     * @return int[]
     */
    public function findPendingTaskIds(array $driveNodeIds, int $minPriority, int $limit = 1000, bool $isBackOffOfNamedNodesIgnored = false): array
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $id): bool => $id > 0)));
        $isPriorityColumnPresent = $this->isPriorityColumnPresent();
        // never failed and due: a task put back for a transient cause is due at its `updated` (deferTask()), with the
        // second of slack of claimNextTask()
        $dueCondition = '"attempts" = 0 AND "updated" <= clock_timestamp() + interval \'1 second\'';
        $conditions = [];
        $parameters = [DriveIndexTask::STATE_PENDING];
        if ($driveNodeIds !== []) {
            $nodeCondition = '"driveNodeId" IN (' . implode(', ', array_fill(0, count($driveNodeIds), '?')) . ')';
            $conditions[] = $isBackOffOfNamedNodesIgnored ? $nodeCondition : '(' . $dueCondition . ' AND ' . $nodeCondition . ')';
            array_push($parameters, ...$driveNodeIds);
        }
        if ($isPriorityColumnPresent) {
            $conditions[] = '(' . $dueCondition . ' AND "priority" >= ?)';
            $parameters[] = $minPriority;
        }
        if ($conditions === []) {
            return [];
        }
        return array_map('intval', $this->getConnection()->fetchFirstColumn(
            'SELECT "id" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "state" = ? AND (' . implode(' OR ', $conditions) . ') '
            . 'ORDER BY ' . ($isPriorityColumnPresent ? '"priority" DESC, ' : '') . '"updated", "id" LIMIT ' . max(1, $limit),
            $parameters
        ));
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
        return is_array($row) ? static::buildClaimedTask($row) : null;
    }

    /**
     * The task a job runs (`contentIndex.freshFirst`): the job's own task when it is being retried (PENDING after a
     * failed attempt: its back-off is kept), else the most urgent waiting task that never failed — highest priority,
     * then the longest waiting (`updated`: a file queued again for its next slice goes behind the others), its own
     * task first among equals — else its own task while it waits. Marked RUNNING; null when nothing waits. A job whose
     * task another job took runs the next one, so the jobs in the queue still cover every waiting task. Without the
     * priority column: {@see claimTask()}.
     */
    public function claimNextTask(int $preferredTaskId): ?DriveIndexTask
    {
        if (!$this->isPriorityColumnPresent()) {
            return $this->claimTask($preferredTaskId);
        }
        $connection = $this->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $returning = ' RETURNING "id", "driveSpaceId", "driveNodeId", "scope", "changeCount", "attempts", "priority"';
        // a retry of the job's own task (its back-off came from the queue) runs that task
        $row = $connection->fetchAssociative(
            'UPDATE "' . $tableName . '" SET "state" = ?, "updated" = now() WHERE "id" = ? AND "state" = ? AND "attempts" > 0' . $returning,
            [DriveIndexTask::STATE_RUNNING, $preferredTaskId, DriveIndexTask::STATE_PENDING]
        );
        if (!is_array($row)) {
            // the highest priority waiting, read through the index (state, priority, updated); then its oldest row
            $row = $connection->fetchAssociative(
                'UPDATE "' . $tableName . '" SET "state" = ?, "updated" = now() WHERE "id" = ('
                // a task put back for a transient cause is due at its `updated` (deferTask()); a second of slack for the
                // column's whole seconds (a fresh row's now() may round up past the clock)
                . 'SELECT "id" FROM "' . $tableName . '" WHERE "state" = ? AND "attempts" = 0 AND "updated" <= clock_timestamp() + interval \'1 second\' AND "priority" = ('
                . 'SELECT max("priority") FROM "' . $tableName . '" WHERE "state" = ? AND "attempts" = 0 AND "updated" <= clock_timestamp() + interval \'1 second\') '
                . 'ORDER BY ("id" = ?) DESC, "updated", "id" LIMIT 1 FOR UPDATE SKIP LOCKED)' . $returning,
                [DriveIndexTask::STATE_RUNNING, DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_PENDING, $preferredTaskId]
            );
        }
        if (!is_array($row)) {
            // the rows of that priority are being taken by other jobs: the job's own task, else any waiting one
            $row = $connection->fetchAssociative(
                'UPDATE "' . $tableName . '" SET "state" = ?, "updated" = now() WHERE "id" = ('
                . 'SELECT "id" FROM "' . $tableName . '" WHERE "state" = ? AND (("attempts" = 0 AND "updated" <= clock_timestamp() + interval \'1 second\') OR "id" = ?) '
                . 'ORDER BY ("id" = ?) DESC, "priority" DESC, "updated", "id" LIMIT 1 FOR UPDATE SKIP LOCKED)' . $returning,
                [DriveIndexTask::STATE_RUNNING, DriveIndexTask::STATE_PENDING, $preferredTaskId, $preferredTaskId]
            );
        }
        return is_array($row) ? static::buildClaimedTask($row) : null;
    }

    /**
     * Whether the tenant's task table has the column `priority` (`app:drive:schema:apply` of 3.10.0); without it the
     * tasks are written and run as before
     */
    public function isPriorityColumnPresent(): bool
    {
        return (bool)$this->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_attribute WHERE "attrelid" = pg_catalog.to_regclass(?) AND "attname" = ? AND NOT "attisdropped")',
            ['"' . DBDriveIndexTaskModel::getTableName() . '"', 'priority']
        );
    }

    /** @param array<string, mixed> $row the claimed row (database row shape, method-local) */
    protected static function buildClaimedTask(array $row): DriveIndexTask
    {
        $driveIndexTask = new DriveIndexTask();
        $driveIndexTask->id = (int)$row['id'];
        $driveIndexTask->driveSpaceId = (int)$row['driveSpaceId'];
        $driveIndexTask->driveNodeId = (int)$row['driveNodeId'];
        $driveIndexTask->scope = (string)$row['scope'];
        $driveIndexTask->changeCount = (int)$row['changeCount'];
        $driveIndexTask->attempts = (int)$row['attempts'];
        $driveIndexTask->priority = isset($row['priority']) ? (int)$row['priority'] : DriveIndexTask::PRIORITY_CHANGE;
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
     * Puts a running task back for a transient cause ({@see DriveIndexTask::TRANSIENT_REASON_CODES}: the search service
     * or the embedder not answering, or the embedder in its pause) without counting an attempt: PENDING, its error and
     * its put-backs in a row noted (`EMBEDDER_UNAVAILABLE (deferred 2)`, a retry count of the maintenance kept behind),
     * due after the back-off of {@see DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS} (`updated` set to that time, so no
     * other job takes it earlier) with its job delayed as long. The answer is the delay in seconds; null (no job) when
     * the row is gone or no longer RUNNING.
     */
    public function deferTask(DriveIndexTask $driveIndexTask, string $errorCode): ?int
    {
        $connection = $this->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $previousErrorCode = (string)$connection->fetchOne('SELECT "lastErrorCode" FROM "' . $tableName . '" WHERE "id" = ?', [(int)$driveIndexTask->id]);
        $deferralCount = preg_match('/\(' . preg_quote(DriveIndexTask::DEFERRAL_MARKER, '/') . '(\d{1,6})\)/', $previousErrorCode, $deferralMatch) === 1 ? (int)$deferralMatch[1] : 0;
        $delaySeconds = static::findTransientRetryDelaySeconds($deferralCount);
        $errorCodeWithCounts = mb_substr($errorCode, 0, 150) . ' (' . DriveIndexTask::DEFERRAL_MARKER . ($deferralCount + 1) . ')';
        if (preg_match('/' . preg_quote(DriveIndexTask::MAINTENANCE_RETRY_MARKER, '/') . '\d{1,4}/', $previousErrorCode, $maintenanceMatch) === 1) {
            $errorCodeWithCounts .= ' (' . $maintenanceMatch[0] . ')';
        }
        $updatedCount = $connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "state" = ?, "updated" = clock_timestamp() + make_interval(secs => ?), "lastErrorCode" = ? WHERE "id" = ? AND "state" = ?',
            [DriveIndexTask::STATE_PENDING, $delaySeconds, mb_substr($errorCodeWithCounts, 0, 255), (int)$driveIndexTask->id, DriveIndexTask::STATE_RUNNING]
        );
        if ($updatedCount !== 1) {
            return null;
        }
        (new DriveIndexTaskMessage((int)$driveIndexTask->id))->dispatch([new DelayStamp($delaySeconds * 1000)]);
        return $delaySeconds;
    }

    /** The back-off of a task put back `$deferralCount` times in a row before ({@see DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS}) */
    public static function findTransientRetryDelaySeconds(int $deferralCount): int
    {
        $delays = DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS;
        return (int)$delays[min(max(0, $deferralCount), count($delays) - 1)];
    }

    /**
     * Records a failed attempt; FAILED after `taskMaxAttempts` (true: give up; the maintenance takes a cause outside the
     * file up again after `heal.retryPauseHours`, {@see retryFailedTasksOfOutsideCauses()}, and the reconcile run any),
     * else PENDING (false: the queue retries). A retry count of the maintenance in the last error is kept behind the new
     * one.
     */
    public function recordFailedAttempt(DriveIndexTask $driveIndexTask, string $errorCode, int $maxAttempts): bool
    {
        $attempts = (int)$driveIndexTask->attempts + 1;
        $isGivenUp = $attempts >= $maxAttempts;
        $this->getConnection()->executeStatement(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "attempts" = ?, "updated" = now(), '
            . '"lastErrorCode" = left(CAST(? AS varchar) || COALESCE(\' (\' || substring("lastErrorCode" COLLATE "C" from CAST(? AS text)) || \')\', \'\'), 255) WHERE "id" = ?',
            [
                $isGivenUp ? DriveIndexTask::STATE_FAILED : DriveIndexTask::STATE_PENDING, $attempts,
                mb_substr($errorCode, 0, 200), DriveIndexTask::MAINTENANCE_RETRY_MARKER . '[0-9]{1,4}', (int)$driveIndexTask->id,
            ]
        );
        return $isGivenUp;
    }

    /**
     * The maintenance's retry of FAILED tasks (`app:drive:maintain`, docs/operations.md › Content index › Self-healing):
     * a task whose last error is a cause outside the file ({@see DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES}: the
     * search service or the embedder down, a timeout, the collection missing) and that failed more than `$pauseMinutes`
     * ago goes back to PENDING with its attempts reset, at backfill priority at most (a person's change goes first),
     * its job sent; the retry is counted in its last error (` (maintenance retry <n>)`). A task retried `$maxRetries`
     * times is final: its last error starts with {@see DriveIndexTask::REASON_RETRIES_EXHAUSTED} and it is never
     * retried again (a change of its file, `app:drive:index:reconcile` or `provision` take it up). A task whose own work
     * threw (`FAILED: <class>`) is final at once. At most `$limit` tasks per call, oldest first; a dry run counts.
     */
    public function retryFailedTasksOfOutsideCauses(int $pauseMinutes, int $maxRetries, int $limit = 1000, bool $isDryRun = false): DriveIndexFailedTaskRetries
    {
        $driveIndexFailedTaskRetries = new DriveIndexFailedTaskRetries();
        $driveIndexFailedTaskRetries->isDryRun = $isDryRun;
        if (!$this->isTaskTablePresent()) {
            return $driveIndexFailedTaskRetries;
        }
        $connection = $this->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $reasonSql = 'substring("lastErrorCode" COLLATE "C" from \'^[A-Z_]+\')';
        $retriesSql = 'COALESCE(CAST(substring("lastErrorCode" COLLATE "C" from \'' . DriveIndexTask::MAINTENANCE_RETRY_MARKER . '([0-9]{1,4})\') AS integer), 0)';
        $outsideReasonCodes = '{' . implode(',', DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES) . '}';
        $outsideCondition = '"state" = ? AND ' . $reasonSql . ' = ANY(CAST(? AS text[]))';
        $outsideParameters = [DriveIndexTask::STATE_FAILED, $outsideReasonCodes];
        $maxRetries = max(0, $maxRetries);
        $limit = max(1, $limit);
        if ($isDryRun) {
            $driveIndexFailedTaskRetries->finalTaskCount = (int)$connection->fetchOne(
                'SELECT count(*) FROM "' . $tableName . '" WHERE ' . $outsideCondition . ' AND ' . $retriesSql . ' >= ?',
                [...$outsideParameters, $maxRetries]
            );
            $driveIndexFailedTaskRetries->retriedTaskCount = min($limit, (int)$connection->fetchOne(
                'SELECT count(*) FROM "' . $tableName . '" WHERE ' . $outsideCondition . ' AND ' . $retriesSql . ' < ? AND "updated" < now() - make_interval(mins => ?)',
                [...$outsideParameters, $maxRetries, max(0, $pauseMinutes)]
            ));
            return $driveIndexFailedTaskRetries;
        }
        // retried often enough: final, named
        $driveIndexFailedTaskRetries->finalTaskCount = (int)$connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "lastErrorCode" = left(CAST(? AS varchar) || \': \' || "lastErrorCode", 255) '
            . 'WHERE ' . $outsideCondition . ' AND ' . $retriesSql . ' >= ?',
            [DriveIndexTask::REASON_RETRIES_EXHAUSTED, ...$outsideParameters, $maxRetries]
        );
        $prioritySql = $this->isPriorityColumnPresent() ? '"priority" = LEAST("task"."priority", ' . DriveIndexTask::PRIORITY_BACKFILL . '), ' : '';
        $taskIds = $connection->fetchFirstColumn(
            'UPDATE "' . $tableName . '" AS "task" SET "state" = ?, "attempts" = 0, "updated" = now(), ' . $prioritySql
            . '"lastErrorCode" = left("retried"."reasonCode" || \' (' . DriveIndexTask::MAINTENANCE_RETRY_MARKER . '\' || ("retried"."retries" + 1) || \')\', 255) '
            . 'FROM (SELECT "id", ' . $reasonSql . ' AS "reasonCode", ' . $retriesSql . ' AS "retries" FROM "' . $tableName . '" '
            . 'WHERE ' . $outsideCondition . ' AND ' . $retriesSql . ' < ? AND "updated" < now() - make_interval(mins => ?) '
            . 'ORDER BY "updated", "id" LIMIT ' . $limit . ' FOR UPDATE SKIP LOCKED) AS "retried" '
            . 'WHERE "task"."id" = "retried"."id" AND "task"."state" = ? RETURNING "task"."id"',
            [DriveIndexTask::STATE_PENDING, ...$outsideParameters, $maxRetries, max(0, $pauseMinutes), DriveIndexTask::STATE_FAILED]
        );
        foreach ($taskIds as $taskId) {
            $this->dispatchTask((int)$taskId);
        }
        $driveIndexFailedTaskRetries->retriedTaskCount = count($taskIds);
        return $driveIndexFailedTaskRetries;
    }

    /**
     * The FAILED tasks by the reason code their last error starts with ({@see DriveIndexTaskFailureCount}): causes
     * outside the file wait for the maintenance's retry, every other code is final. Empty without the table.
     */
    public function countFailedTasksByReason(): DriveIndexTaskFailureCounts
    {
        $driveIndexTaskFailureCounts = new DriveIndexTaskFailureCounts();
        if (!$this->isTaskTablePresent()) {
            return $driveIndexTaskFailureCounts;
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT COALESCE(substring("lastErrorCode" COLLATE "C" from \'^[A-Z_]+\'), ?) AS "reasonCode", count(*) AS "taskCount" FROM "' . DBDriveIndexTaskModel::getTableName() . '" '
            . 'WHERE "state" = ? GROUP BY 1 ORDER BY 1',
            [DriveIndexTask::REASON_UNKNOWN, DriveIndexTask::STATE_FAILED]
        );
        foreach ($rows as $row) {
            $driveIndexTaskFailureCount = DriveIndexTaskFailureCount::create((string)$row['reasonCode'], (int)$row['taskCount']);
            $driveIndexTaskFailureCounts->add($driveIndexTaskFailureCount);
        }
        return $driveIndexTaskFailureCounts;
    }

    /**
     * The live files of the given spaces whose index work is owed: a NODE or CONTENT task PENDING or RUNNING (FAILED
     * ones wait for the maintenance and are not counted), and of them those with a NODE task (their words are not in
     * the index yet). One count over the task table's unique index (space, node, scope); null without the table or on
     * a failure (the answer's fields stay unknown).
     *
     * @param int[] $driveSpaceIds
     */
    public function countPendingFilesOfSpaces(array $driveSpaceIds): ?DriveIndexPendingFileCounts
    {
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds), static fn(int $id): bool => $id > 0)));
        if ($driveSpaceIds === []) {
            return DriveIndexPendingFileCounts::create(0, 0);
        }
        try {
            if (!$this->isTaskTablePresent()) {
                return null;
            }
            $row = $this->getConnection()->fetchAssociative(
                'SELECT COUNT(DISTINCT "task"."driveNodeId") AS "pendingFileCount",'
                . ' COUNT(DISTINCT CASE WHEN "task"."scope" = ? THEN "task"."driveNodeId" END) AS "wordsPendingFileCount"'
                . ' FROM "' . DBDriveIndexTaskModel::getTableName() . '" "task"'
                . ' JOIN "' . DBDriveNodeModel::getTableName() . '" "node" ON "node"."id" = "task"."driveNodeId"'
                . ' WHERE "task"."driveSpaceId" = ANY(CAST(? AS bigint[])) AND "task"."scope" = ANY(CAST(? AS text[]))'
                . ' AND "task"."state" = ANY(CAST(? AS text[])) AND "node"."nodeType" = ? AND "node"."trashedAt" IS NULL',
                [DriveIndexTask::SCOPE_NODE, '{' . implode(',', $driveSpaceIds) . '}', '{' . DriveIndexTask::SCOPE_NODE . ',' . DriveIndexTask::SCOPE_CONTENT . '}',
                    '{' . DriveIndexTask::STATE_PENDING . ',' . DriveIndexTask::STATE_RUNNING . '}', DriveNode::NODE_TYPE_FILE]
            );
            return DriveIndexPendingFileCounts::create((int)($row['pendingFileCount'] ?? 0), (int)($row['wordsPendingFileCount'] ?? 0));
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] count of files with owed index work failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
    }

    /**
     * Of the given nodes, those that have a task row of any state (work owed, or FAILED and left to the maintenance's
     * retry): the self-healing passes leave them alone
     *
     * @param int[] $driveNodeIds
     * @return int[]
     */
    public function findNodeIdsWithTask(array $driveNodeIds): array
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $id): bool => $id > 0)));
        if ($driveNodeIds === [] || !$this->isTaskTablePresent()) {
            return [];
        }
        return array_map('intval', $this->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT "driveNodeId" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "driveNodeId" = ANY(CAST(? AS bigint[]))',
            ['{' . implode(',', $driveNodeIds) . '}']
        ));
    }

    /**
     * Dispatches again the tasks whose job was lost: the RUNNING ones untouched for `$staleMinutes` (a worker that died;
     * with `$includeFailed` the FAILED ones too, the reconcile run), and of the PENDING ones untouched as long those
     * without a job of their own waiting in `drive_index` ({@see findTaskIdsWithWaitingJob()}: a backlog with its jobs
     * queued is not lost; run {@see compactIndexQueue()} first, as the maintenance does). Most urgent first: highest priority, then the
     * longest untouched. A task put back for its back-off ({@see deferTask()}: `updated` ahead) is never taken. At most
     * `$limit`; the number dispatched. `$runningStaleMinutes` (null: `$staleMinutes`) is how long a RUNNING task must
     * be untouched: reconcile and provision send every waiting task (`$staleMinutes` 0) but never take a task a live
     * worker is processing.
     */
    public function dispatchStaleTasks(int $staleMinutes, bool $includeFailed = false, int $limit = 1000, ?int $runningStaleMinutes = null): int
    {
        if (!$this->isTaskTablePresent()) {
            return 0;
        }
        $limit = max(1, $limit);
        $orderBy = ($this->isPriorityColumnPresent() ? '"priority" DESC, ' : '') . '"updated", "id"';
        $states = [DriveIndexTask::STATE_RUNNING];
        if ($includeFailed) {
            $states[] = DriveIndexTask::STATE_FAILED;
        }
        // the tasks the reset below sets PENDING get their jobs here: they are not lost ones (excluded by id)
        $taskIdsWithWaitingJob = $this->findTaskIdsWithWaitingJob();
        $taskIds = $this->markStaleTasksPending(
            '"state" = ANY(CAST(? AS text[])) AND ("state" = ? OR "updated" < now() - make_interval(mins => ?))',
            ['{' . implode(',', $states) . '}', $includeFailed ? DriveIndexTask::STATE_FAILED : '-', $runningStaleMinutes ?? $staleMinutes],
            $orderBy,
            $limit
        );
        $lostPendingLimit = $limit - count($taskIds);
        if ($lostPendingLimit > 0) {
            $taskIds = [...$taskIds, ...$this->markStaleTasksPending(
                '"state" = ? AND "updated" < now() - make_interval(mins => ?) AND NOT ("id" = ANY(CAST(? AS bigint[])))',
                [DriveIndexTask::STATE_PENDING, $staleMinutes, '{' . implode(',', [...$taskIdsWithWaitingJob, ...$taskIds]) . '}'],
                $orderBy,
                $lostPendingLimit
            )];
        }
        foreach ($taskIds as $taskId) {
            $this->dispatchTask((int)$taskId);
        }
        return count($taskIds);
    }

    /**
     * The PENDING tasks without a job of their own waiting in `drive_index` (undelivered, a delayed one included; the
     * task id read from each job by the queue's codec, {@see findTaskIdsWithWaitingJob()}); every waiting task when the
     * job table is missing
     */
    public function countLostPendingJobs(): int
    {
        $taskIdsWithWaitingJob = $this->findTaskIdsWithWaitingJob();
        return (int)$this->getConnection()->fetchOne(
            'SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "state" = ? AND NOT ("id" = ANY(CAST(? AS bigint[])))',
            [DriveIndexTask::STATE_PENDING, '{' . implode(',', $taskIdsWithWaitingJob) . '}']
        );
    }

    /**
     * The ids of the tasks that have an undelivered `drive_index` job (each job's task id read with
     * {@see DriveQueueJsonCodec::decode()}, as a consumer reads it; a job that does not decode counts for none)
     *
     * @return int[]
     */
    public function findTaskIdsWithWaitingJob(): array
    {
        $taskIds = [];
        $this->visitWaitingIndexJobs(static function (int $jobId, ?int $driveIndexTaskId) use (&$taskIds): void {
            if ($driveIndexTaskId !== null) {
                $taskIds[$driveIndexTaskId] = $driveIndexTaskId;
            }
        });
        return array_values($taskIds);
    }

    /**
     * Compacts the `drive_index` queue (`app:drive:maintain` before the lost jobs, `app:drive:index:compact-queue`):
     * of the undelivered jobs, those whose task no longer exists or is not PENDING are deleted, and of a PENDING task's
     * jobs one is kept: the earliest still delayed (the job of its back-off), else the earliest. Each job's task id is
     * read by the queue's codec; a job that does not decode, and one younger than
     * {@see QUEUE_COMPACTION_SETTLING_SECONDS} (its task may not be committed yet), is kept. At most `$limit` deletions,
     * in batches of {@see QUEUE_COMPACTION_DELETE_BATCH}; a dry run counts.
     */
    public function compactIndexQueue(bool $isDryRun = false, int $limit = self::QUEUE_COMPACTION_DEFAULT_LIMIT): DriveIndexQueueCompaction
    {
        $driveIndexQueueCompaction = new DriveIndexQueueCompaction();
        $driveIndexQueueCompaction->isDryRun = $isDryRun;
        if (!$this->isTaskTablePresent() || !$this->isIndexJobTablePresent()) {
            return $driveIndexQueueCompaction;
        }
        /** @var array<int, array<int, array{0: int, 1: bool, 2: bool}>> $jobsByTaskId method-local: job id, delayed, settled */
        $jobsByTaskId = [];
        $this->visitWaitingIndexJobs(static function (int $jobId, ?int $driveIndexTaskId, bool $isDelayed, bool $isSettled) use (&$jobsByTaskId, $driveIndexQueueCompaction): void {
            $driveIndexQueueCompaction->checkedJobCount++;
            if ($driveIndexTaskId === null) {
                $driveIndexQueueCompaction->unreadableJobCount++;
                return;
            }
            // visited by available_at, then id: the first of a task is its earliest
            $jobsByTaskId[$driveIndexTaskId][] = [$jobId, $isDelayed, $isSettled];
        });
        $statesByTaskId = $this->findStatesOfTasks(array_keys($jobsByTaskId));
        $limit = max(1, $limit);
        $deletedJobIds = [];
        foreach ($jobsByTaskId as $driveIndexTaskId => $jobs) {
            $state = $statesByTaskId[$driveIndexTaskId] ?? null;
            $keptJobId = null;
            if ($state === DriveIndexTask::STATE_PENDING) {
                $keptJobId = $jobs[0][0];
                foreach ($jobs as [$jobId, $isDelayed]) {
                    if ($isDelayed) {
                        $keptJobId = $jobId;
                        break;
                    }
                }
            }
            foreach ($jobs as [$jobId, , $isSettled]) {
                if ($jobId === $keptJobId || !$isSettled) {
                    $driveIndexQueueCompaction->keptJobCount++;
                    continue;
                }
                if (count($deletedJobIds) >= $limit) {
                    $driveIndexQueueCompaction->isLimitReached = true;
                    $driveIndexQueueCompaction->keptJobCount++;
                    continue;
                }
                $deletedJobIds[] = $jobId;
                if ($state === null) {
                    $driveIndexQueueCompaction->deletedJobsOfMissingTaskCount++;
                } elseif ($state !== DriveIndexTask::STATE_PENDING) {
                    $driveIndexQueueCompaction->deletedJobsOfTaskNotPendingCount++;
                } else {
                    $driveIndexQueueCompaction->deletedDuplicateJobCount++;
                }
            }
        }
        if (!$isDryRun) {
            foreach (array_chunk($deletedJobIds, self::QUEUE_COMPACTION_DELETE_BATCH) as $deletedJobIdBatch) {
                // never a job a consumer took meanwhile
                $this->getConnection()->executeStatement(
                    'DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ? AND delivered_at IS NULL AND id = ANY(CAST(? AS bigint[]))',
                    [DriveIndexTaskHandler::TRANSPORT, '{' . implode(',', $deletedJobIdBatch) . '}']
                );
            }
        }
        return $driveIndexQueueCompaction;
    }

    /**
     * Calls `$visitJob(int $jobId, ?int $driveIndexTaskId, bool $isDelayed, bool $isSettled)` for every undelivered
     * `drive_index` job, by `available_at` then id, read in batches of {@see QUEUE_SCAN_BATCH}: the task id as the
     * queue's codec decodes the job (null: not a decodable index job), delayed = available in the future, settled =
     * older than {@see QUEUE_COMPACTION_SETTLING_SECONDS}. Nothing without the job table.
     */
    protected function visitWaitingIndexJobs(callable $visitJob): void
    {
        if (!$this->isIndexJobTablePresent()) {
            return;
        }
        $driveQueueJsonCodec = new DriveQueueJsonCodec();
        $utcTimeZone = new DateTimeZone('UTC');
        // the transport writes available_at and created_at in UTC
        $now = new DateTimeImmutable('now', $utcTimeZone);
        $settledBefore = $now->modify('-' . self::QUEUE_COMPACTION_SETTLING_SECONDS . ' seconds');
        $afterAvailableAt = null;
        $afterJobId = 0;
        do {
            $rows = $this->getConnection()->fetchAllAssociative(
                'SELECT id, body, headers, available_at, (available_at > ?) AS is_delayed, (created_at <= ?) AS is_settled FROM ' . DriveDoctrineTransportFactory::TABLE_NAME
                . ' WHERE queue_name = ? AND delivered_at IS NULL' . ($afterAvailableAt !== null ? ' AND (available_at, id) > (CAST(? AS timestamp), ?)' : '')
                . ' ORDER BY available_at, id LIMIT ' . self::QUEUE_SCAN_BATCH,
                [$now, $settledBefore, DriveIndexTaskHandler::TRANSPORT, ...($afterAvailableAt !== null ? [$afterAvailableAt, $afterJobId] : [])],
                [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE]
            );
            foreach ($rows as $row) {
                $visitJob((int)$row['id'], static::readTaskIdOfJob($driveQueueJsonCodec, $row), (bool)$row['is_delayed'], (bool)$row['is_settled']);
            }
            if ($rows !== []) {
                $lastRow = $rows[count($rows) - 1];
                $afterAvailableAt = (string)$lastRow['available_at'];
                $afterJobId = (int)$lastRow['id'];
            }
        } while (count($rows) >= self::QUEUE_SCAN_BATCH);
    }

    /**
     * The task id of a queued job as a consumer decodes it ({@see DriveQueueJsonCodec::decode()}); null for a job the
     * codec refuses or of another message class
     *
     * @param array<string, mixed> $row the job's row (database row shape, method-local)
     */
    protected static function readTaskIdOfJob(DriveQueueJsonCodec $driveQueueJsonCodec, array $row): ?int
    {
        $headers = is_string($row['headers'] ?? null) ? json_decode($row['headers'], true, 4) : null;
        try {
            $message = $driveQueueJsonCodec->decode(['body' => $row['body'] ?? null, 'headers' => is_array($headers) ? $headers : []])->getMessage();
        } catch (Throwable) {
            return null;
        }
        return $message instanceof DriveIndexTaskMessage && $message->driveIndexTaskId !== null ? (int)$message->driveIndexTaskId : null;
    }

    /**
     * The states of the given tasks by id (a task that does not exist has none)
     *
     * @param int[] $driveIndexTaskIds
     * @return array<int, string> method-local lookup of the compaction
     */
    protected function findStatesOfTasks(array $driveIndexTaskIds): array
    {
        $statesByTaskId = [];
        foreach (array_chunk($driveIndexTaskIds, self::QUEUE_SCAN_BATCH) as $driveIndexTaskIdBatch) {
            $statesByTaskId += array_map('strval', $this->getConnection()->fetchAllKeyValue(
                'SELECT "id", "state" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "id" = ANY(CAST(? AS bigint[]))',
                ['{' . implode(',', $driveIndexTaskIdBatch) . '}']
            ));
        }
        return $statesByTaskId;
    }

    /** Whether the job table of the queue exists (`app:drive:schema:apply`) */
    protected function isIndexJobTablePresent(): bool
    {
        return (bool)$this->getConnection()->fetchOne('SELECT pg_catalog.to_regclass(?) IS NOT NULL', [DriveDoctrineTransportFactory::TABLE_NAME]);
    }

    /**
     * Marks up to `$limit` tasks of `$condition` PENDING (attempts reset for a FAILED one), most urgent first; their ids
     *
     * @param array<int, mixed> $parameters the condition's parameters
     * @return int[]
     */
    protected function markStaleTasksPending(string $condition, array $parameters, string $orderBy, int $limit): array
    {
        $tableName = DBDriveIndexTaskModel::getTableName();
        return array_map('intval', $this->getConnection()->fetchFirstColumn(
            'UPDATE "' . $tableName . '" SET "state" = ?, "attempts" = CASE WHEN "state" = ? THEN 0 ELSE "attempts" END, "updated" = now() '
            . 'WHERE "id" IN (SELECT "id" FROM "' . $tableName . '" WHERE ' . $condition . ' ORDER BY ' . $orderBy . ' LIMIT ' . max(1, $limit) . ' FOR UPDATE SKIP LOCKED) RETURNING "id"',
            [DriveIndexTask::STATE_PENDING, DriveIndexTask::STATE_FAILED, ...$parameters]
        ));
    }

    /**
     * The task rows by state and the age of the oldest (the status of the content index); of the waiting ones those
     * of changes (priority above a backfill's) and the age of the oldest of them, and those of owed passages
     */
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
        $tableName = DBDriveIndexTaskModel::getTableName();
        $driveIndexTaskCounts->pendingContentCount = (int)$this->getConnection()->fetchOne(
            'SELECT count(*) FROM "' . $tableName . '" WHERE "state" = ? AND "scope" = ?',
            [DriveIndexTask::STATE_PENDING, DriveIndexTask::SCOPE_CONTENT]
        );
        if ($this->isPriorityColumnPresent()) {
            $freshRow = $this->getConnection()->fetchAssociative(
                'SELECT count(*) AS "taskCount", COALESCE(EXTRACT(EPOCH FROM now() - min("created"))::bigint, 0) AS "oldestAgeSeconds" FROM "' . $tableName . '" '
                . 'WHERE "state" = ? AND "priority" > ?',
                [DriveIndexTask::STATE_PENDING, DriveIndexTask::PRIORITY_BACKFILL]
            );
            $driveIndexTaskCounts->pendingChangeCount = (int)($freshRow['taskCount'] ?? 0);
            $driveIndexTaskCounts->oldestChangeAgeSeconds = (int)($freshRow['oldestAgeSeconds'] ?? 0);
        }
        if ($driveIndexTaskCounts->failedCount > 0) {
            $driveIndexTaskCounts->failureCounts = $this->countFailedTasksByReason();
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
    protected function writeTasksForNodeIdsOfQuery(string $nodeIdSql, array $parameters, int $driveSpaceId, int $priority = DriveIndexTask::PRIORITY_BACKFILL): int
    {
        if (!$this->isTaskWritingAllowed()) {
            return 0;
        }
        $isPriorityColumnPresent = $this->isPriorityColumnPresent();
        $writtenCount = 0;
        $afterNodeId = 0;
        do {
            $nodeIds = $this->getConnection()->fetchFirstColumn($nodeIdSql, [...$parameters, $afterNodeId]);
            foreach ($nodeIds as $nodeId) {
                $this->upsertTask($driveSpaceId, (int)$nodeId, DriveIndexTask::SCOPE_NODE, $priority, $isPriorityColumnPresent);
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

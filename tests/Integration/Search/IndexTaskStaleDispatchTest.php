<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The maintenance's stale rule (`DriveIndexTasksService::dispatchStaleTasks()`, docs/operations.md › Content index):
 * a waiting task whose job is still queued is not lost, the lost ones are sent most urgent first, a task waiting for
 * its back-off is never taken. Needs only PostgreSQL (the task rows are written directly).
 */
class IndexTaskStaleDispatchTest extends ServerApiTestCase
{
    public const int BACKLOG_TASKS = 1200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteIndexJobsAndTasks();
    }

    protected function tearDown(): void
    {
        $this->deleteIndexJobsAndTasks();
        parent::tearDown();
    }

    public function testLostPriorityTasksAreSentBeforeTheBacklogWithinTheLimit(): void
    {
        // a backlog and two tasks of a person's change, all untouched for an hour, none with a job (all lost)
        $this->insertTasks(1, self::BACKLOG_TASKS, DriveIndexTask::PRIORITY_BACKFILL, '2 hours');
        $priorityTaskIds = $this->insertTasks(100000, 2, DriveIndexTask::PRIORITY_CHANGE, '1 hour');
        $this->assertSame(20, DriveIndexTask::PRIORITY_CHANGE);

        $dispatchedCount = $this->getIndexTasksService()->dispatchStaleTasks(30, false, 1000);

        $this->assertSame(1000, $dispatchedCount);
        $dispatchedTaskIds = $this->findQueuedTaskIds();
        $this->assertCount(1000, $dispatchedTaskIds);
        foreach ($priorityTaskIds as $priorityTaskId) {
            $this->assertContains($priorityTaskId, $dispatchedTaskIds, 'the newest tasks of the highest priority go first');
        }
    }

    public function testAWaitingBacklogWithQueuedJobsIsNotLost(): void
    {
        // the backlog's jobs still wait behind a slow embedder; only the two priority tasks lost theirs
        $backlogTaskIds = $this->insertTasks(1, self::BACKLOG_TASKS, DriveIndexTask::PRIORITY_BACKFILL, '2 hours');
        $priorityTaskIds = $this->insertTasks(100000, 2, DriveIndexTask::PRIORITY_CHANGE, '1 hour');
        $this->insertQueuedJobs($backlogTaskIds);
        // a task put back for its back-off (due in a minute) has its delayed job: never taken
        $deferredTaskIds = $this->insertTasks(200000, 1, DriveIndexTask::PRIORITY_CHANGE, '-1 minute');
        $this->insertQueuedJobs($deferredTaskIds);

        $dispatchedCount = $this->getIndexTasksService()->dispatchStaleTasks(30, false, 1000);

        $this->assertSame(2, $dispatchedCount, 'no duplicate jobs for the waiting backlog');
        $queuedTaskIds = $this->findQueuedTaskIds();
        $this->assertCount(self::BACKLOG_TASKS + 1 + 2, $queuedTaskIds);
        foreach ($priorityTaskIds as $priorityTaskId) {
            $this->assertContains($priorityTaskId, $queuedTaskIds);
        }
        $this->assertSame(0, $this->getIndexTasksService()->countLostPendingJobs());
        $this->assertSame(0, $this->getIndexTasksService()->dispatchStaleTasks(30, false, 1000), 'a second run sends nothing');
    }

    public function testTasksResetFromRunningAreNotCountedAsLostPendingOnes(): void
    {
        // a backlog with its jobs queued, two RUNNING tasks of a dead worker: only the two get a job
        $this->insertQueuedJobs($this->insertTasks(1, 5, DriveIndexTask::PRIORITY_BACKFILL, '2 hours'));
        $runningTaskIds = $this->insertTasks(100, 2, DriveIndexTask::PRIORITY_CHANGE, '1 hour', DriveIndexTask::STATE_RUNNING);

        $this->assertSame(2, $this->getIndexTasksService()->dispatchStaleTasks(30));
        $queuedTaskIds = $this->findQueuedTaskIds();
        $this->assertCount(7, $queuedTaskIds, 'no duplicate for the backlog');
        foreach ($runningTaskIds as $runningTaskId) {
            $this->assertContains($runningTaskId, $queuedTaskIds);
        }
    }

    public function testReconcileLeavesATaskALiveWorkerProcesses(): void
    {
        // reconcile / provision: every FAILED and waiting task, a RUNNING one only when its worker is gone
        $liveTaskIds = $this->insertTasks(1, 1, DriveIndexTask::PRIORITY_CHANGE, '1 minute', DriveIndexTask::STATE_RUNNING);
        $deadTaskIds = $this->insertTasks(10, 1, DriveIndexTask::PRIORITY_CHANGE, '1 hour', DriveIndexTask::STATE_RUNNING);
        $failedTaskIds = $this->insertTasks(20, 1, DriveIndexTask::PRIORITY_CHANGE, '1 minute', DriveIndexTask::STATE_FAILED);

        $this->assertSame(2, $this->getIndexTasksService()->dispatchStaleTasks(0, true, 1000, 30));
        $queuedTaskIds = $this->findQueuedTaskIds();
        $this->assertEqualsCanonicalizing([...$deadTaskIds, ...$failedTaskIds], $queuedTaskIds);
        $this->assertSame(DriveIndexTask::STATE_RUNNING, EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "state" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "id" = ?',
            [$liveTaskIds[0]]
        ), 'the live worker keeps its task');
    }

    /**
     * Inserts `$count` NODE tasks (`$state`, PENDING by default) for nodes from `$firstNodeId`, last touched `$age` ago (a negative age: due
     * in the future, as a deferred task); their ids
     *
     * @return int[]
     */
    protected function insertTasks(int $firstNodeId, int $count, int $priority, string $age, string $state = DriveIndexTask::STATE_PENDING): array
    {
        return array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'INSERT INTO "' . DBDriveIndexTaskModel::getTableName() . '" ("driveSpaceId", "driveNodeId", "scope", "state", "changeCount", "attempts", "priority", "created", "updated") '
            . 'SELECT 1, "nodeId", ?, ?, 1, 0, ?, now(), now() - CAST(? AS interval) FROM generate_series(CAST(? AS bigint), CAST(? AS bigint)) AS "nodeId" RETURNING "id"',
            [DriveIndexTask::SCOPE_NODE, $state, $priority, $age, $firstNodeId, $firstNodeId + $count - 1]
        ));
    }

    /** @param int[] $driveIndexTaskIds */
    protected function insertQueuedJobs(array $driveIndexTaskIds): void
    {
        foreach ($driveIndexTaskIds as $driveIndexTaskId) {
            EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'INSERT INTO "messenger_messages" ("body", "headers", "queue_name", "created_at", "available_at") VALUES (?, ?, ?, now(), now())',
                ['{"driveIndexTaskId":' . $driveIndexTaskId . '}', '{}', 'drive_index']
            );
        }
    }

    /** @return int[] the task ids of the queued `drive_index` jobs (test-local decoding of the body) */
    protected function findQueuedTaskIds(): array
    {
        $taskIds = [];
        foreach (EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn('SELECT "body" FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_index']) as $body) {
            $decoded = json_decode((string)$body, true);
            $fields = is_array($decoded['fields'] ?? null) ? $decoded['fields'] : (is_array($decoded) ? $decoded : []);
            if (isset($fields['driveIndexTaskId'])) {
                $taskIds[] = (int)$fields['driveIndexTaskId'];
            }
        }
        return $taskIds;
    }

    protected function deleteIndexJobsAndTasks(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_index']);
        $connection->executeStatement('DELETE FROM "' . DBDriveIndexTaskModel::getTableName() . '"');
    }

    protected function getIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }
}

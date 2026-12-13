<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Console\Tester\CommandTester;
use Doctrine\DBAL\Types\Types;
use DateTimeZone;
use DateTimeImmutable;
use DDD\Symfony\Commands\CloudDrive\DriveIndexCompactQueue;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskMessage;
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

    public function testTheCompactionKeepsOneJobPerWaitingTaskAndDropsTheRest(): void
    {
        $pendingTaskIds = $this->insertTasks(1, 1, DriveIndexTask::PRIORITY_CHANGE, '1 hour');
        $duplicateJobIds = $this->insertQueuedJobs([$pendingTaskIds[0], $pendingTaskIds[0], $pendingTaskIds[0]], -1800);
        // a task waiting for its back-off: its delayed job is kept, not the older one
        $deferredTaskIds = $this->insertTasks(10, 1, DriveIndexTask::PRIORITY_CHANGE, '-1 minute');
        $this->insertQueuedJobs($deferredTaskIds, -1800);
        $delayedJobIds = $this->insertQueuedJobs($deferredTaskIds, 60);
        $failedTaskIds = $this->insertTasks(20, 1, DriveIndexTask::PRIORITY_CHANGE, '1 hour', DriveIndexTask::STATE_FAILED);
        $runningTaskIds = $this->insertTasks(30, 1, DriveIndexTask::PRIORITY_CHANGE, '1 minute', DriveIndexTask::STATE_RUNNING);
        $this->insertQueuedJobs([...$failedTaskIds, ...$runningTaskIds], -1800);
        // most jobs of the field: their task was done and deleted
        $this->insertQueuedJobs(range(900001, 900040), -1800);
        // kept: a job just sent (its task may not be committed yet) and one no codec reads
        $freshJobIds = $this->insertQueuedJobs([900100], 0, 5);
        $unreadableJobIds = [$this->insertRawJob('not json', '{}')];

        $dryRun = $this->getIndexTasksService()->compactIndexQueue(true);
        $this->assertTrue($dryRun->isDryRun);
        $this->assertSame(49, $dryRun->checkedJobCount);
        $this->assertSame(40, $dryRun->deletedJobsOfMissingTaskCount);
        $this->assertSame(2, $dryRun->deletedJobsOfTaskNotPendingCount);
        $this->assertSame(3, $dryRun->deletedDuplicateJobCount);
        $this->assertSame(1, $dryRun->unreadableJobCount);
        $this->assertCount(49, $this->findQueuedJobIds(), 'a dry run deletes nothing');

        $driveIndexQueueCompaction = $this->getIndexTasksService()->compactIndexQueue();
        $this->assertSame(45, $driveIndexQueueCompaction->getDeletedJobCount());
        $this->assertSame([$duplicateJobIds[0], $delayedJobIds[0], $freshJobIds[0], $unreadableJobIds[0]], $this->findQueuedJobIds());
        $this->assertFalse($this->getIndexTasksService()->compactIndexQueue()->hasWork(), 'a second run finds nothing');
    }

    public function testTheCompactionStopsAtItsLimit(): void
    {
        $this->insertQueuedJobs(range(900001, 900005), -1800);
        $driveIndexQueueCompaction = $this->getIndexTasksService()->compactIndexQueue(false, 2);
        $this->assertSame(2, $driveIndexQueueCompaction->getDeletedJobCount());
        $this->assertTrue($driveIndexQueueCompaction->isLimitReached);
        $this->assertCount(3, $this->findQueuedJobIds());
    }

    public function testATaskWithoutAJobOfItsOwnIsLostDespiteDuplicatesOfAnother(): void
    {
        // the difference PENDING − waiting jobs is 0 here; per task one is lost
        $taskWithDuplicatesIds = $this->insertTasks(1, 1, DriveIndexTask::PRIORITY_BACKFILL, '2 hours');
        $this->insertQueuedJobs([$taskWithDuplicatesIds[0], $taskWithDuplicatesIds[0]]);
        $lostTaskIds = $this->insertTasks(10, 1, DriveIndexTask::PRIORITY_CHANGE, '1 hour');

        $this->assertSame(1, $this->getIndexTasksService()->countLostPendingJobs());
        $this->assertSame(1, $this->getIndexTasksService()->dispatchStaleTasks(30));
        $this->assertContains($lostTaskIds[0], $this->findQueuedTaskIds());
    }

    public function testAJobOfATaskGoneEndsWithoutWork(): void
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        $driveContentIndexService->runTaskById(900001);
        $this->assertSame(0, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '"'));
        $this->assertSame([], $this->findQueuedJobIds());
    }

    public function testTheCompactQueueCommandCountsOnADryRun(): void
    {
        $this->insertQueuedJobs(range(900001, 900003), -1800);
        $commandTester = new CommandTester(new DriveIndexCompactQueue());
        $commandTester->execute(['--dryRun' => true, '--format' => 'json']);
        $counts = json_decode($commandTester->getDisplay(), true);
        $this->assertSame(3, $counts['deletedJobsOfMissingTask']);
        $this->assertTrue($counts['dryRun']);
        $this->assertCount(3, $this->findQueuedJobIds());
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

    /**
     * Inserts a `drive_index` job per task, encoded by the queue's codec as the transport writes it: available
     * `$availableInSeconds` from now (negative: in the past), created `$createdSecondsAgo` ago; the job ids
     *
     * @param int[] $driveIndexTaskIds
     * @return int[]
     */
    protected function insertQueuedJobs(array $driveIndexTaskIds, int $availableInSeconds = 0, int $createdSecondsAgo = 3600): array
    {
        $jobIds = [];
        foreach ($driveIndexTaskIds as $driveIndexTaskId) {
            $encodedEnvelope = (new DriveQueueJsonCodec())->encode(new Envelope(new DriveIndexTaskMessage($driveIndexTaskId)));
            $jobIds[] = $this->insertRawJob((string)$encodedEnvelope['body'], (string)json_encode($encodedEnvelope['headers']), $availableInSeconds, $createdSecondsAgo);
        }
        return $jobIds;
    }

    protected function insertRawJob(string $body, string $headers, int $availableInSeconds = 0, int $createdSecondsAgo = 3600): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'INSERT INTO "messenger_messages" ("body", "headers", "queue_name", "created_at", "available_at") VALUES (?, ?, ?, ?, ?) RETURNING "id"',
            [$body, $headers, 'drive_index', $now->modify('-' . $createdSecondsAgo . ' seconds'), $now->modify(($availableInSeconds >= 0 ? '+' : '') . $availableInSeconds . ' seconds')],
            [3 => Types::DATETIME_IMMUTABLE, 4 => Types::DATETIME_IMMUTABLE]
        );
    }

    /** @return int[] the ids of the waiting `drive_index` jobs */
    protected function findQueuedJobIds(): array
    {
        return array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn('SELECT "id" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "id"', ['drive_index']));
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

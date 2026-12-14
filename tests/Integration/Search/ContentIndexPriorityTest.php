<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\EmbedCountingDriveContentIndexService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Symfony\Commands\CloudDrive\DriveIndexReindex;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The index under a backlog (Qdrant, `DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`, the fake embedder counting its texts):
 * facts first (a file is found by its name and words at once, its vectors follow in a task of scope CONTENT), fresh
 * first (an upload overtakes the waiting backfill), no vector made twice (facts kept, a new version embeds only its
 * changed passages, a reconcile embeds nothing), `chunk.maxDensePerFile`, and the queue without the priority column
 * (code before schema).
 */
class ContentIndexPriorityTest extends ServerApiTestCase
{
    public const int PASSAGES_PER_TASK_RUN = 40;

    public const int MAX_DENSE_PASSAGES_PER_FILE = 100;

    protected string $collectionPrefix = '';

    protected ?EmbedCountingDriveContentIndexService $embedCountingDriveContentIndexService = null;

    protected function setUp(): void
    {
        parent::setUp();
        $qdrantUrl = (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME);
        if ($qdrantUrl === '' || @file_get_contents(rtrim($qdrantUrl, '/') . '/collections') === false) {
            $this->markTestSkipped('Needs a Qdrant (' . ContentSearchTest::QDRANT_URL_TEST_ENV_NAME . ').');
        }
        $this->collectionPrefix = 'test' . bin2hex(random_bytes(4));
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, $qdrantUrl);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.engine', DriveContentIndexSettings::ENGINE_QDRANT);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.collectionPrefix', $this->collectionPrefix);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_FAKE);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.denseScoreThreshold', 0.05);
        // one passage per paragraph of the fixtures
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.characters', 200);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.overlapPercent', 0);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.maxDensePerFile', self::MAX_DENSE_PASSAGES_PER_FILE);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.maxPassagesPerTaskRun', self::PASSAGES_PER_TASK_RUN);
        $this->embedCountingDriveContentIndexService = new EmbedCountingDriveContentIndexService(64);
        $this->getContentIndexService()->provisionTenant();
        $this->deleteQueuedJobs();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->collectionPrefix !== '') {
                static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME));
                $this->getContentIndexService()->dropTenant();
            }
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
            static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, null);
            parent::tearDown();
        }
    }

    public function testAFileIsFoundByItsWordsFirstAndNoVectorIsMadeTwice(): void
    {
        $space = $this->createSpace('facts-first', ['facts-first']);
        $claims = static::writerClaims('account:1', ['facts-first']);
        $file = $this->uploadFile((int)$space['id'], 'handbook.md', static::buildPassagesText(150, 'handbook', []), $claims, [], 'v1');
        $driveNodeId = (int)$file['driveNode']['id'];
        // nothing indexed yet: the answer owes the file's index work and its words (3.15.3), found by name meanwhile
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('handbook'), null, $claims));
        $this->assertSame([1, 1], [$answer['contentIndexPendingFileCount'] ?? null, $answer['contentWordsPendingFileCount'] ?? null], json_encode($answer));

        // the first run asks for the text (facts only); after it the NODE task writes every point by its words, the
        // facts with their kept vector, no passage vector
        $this->runNextIndexJob();
        $this->assertCount(1, $this->scrollPointsOfNode($driveNodeId));
        $this->runQueues(static fn (): bool => false, 'drive_derive');
        $this->runNextIndexJob();
        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertCount(151, $points, 'FACTS and 150 CONTENT points at once');
        $this->assertSame(1, $this->countPointsWithDenseVector($points), 'only the facts have their vector yet');
        $this->assertSame(1, $this->countEmbeddedTexts(), 'the facts are embedded once (the first run without text kept them)');
        $this->assertSame(1, $this->countTasksOfScope(DriveIndexTask::SCOPE_CONTENT), 'the vectors are owed by a CONTENT task');
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('handbook marker137'), null, $claims));
        $this->assertSame('handbook.md', static::elements($answer['items'])[0]['name'] ?? null, 'found by its words before any passage vector: ' . json_encode($answer));
        // the answer says the file's meaning is still owed (3.15.2)
        $this->assertTrue(static::elements($answer['items'])[0]['isMeaningPending'] ?? null, 'the passages wait for their vectors');
        $this->assertSame(1, $answer['meaningPendingFileCount'] ?? null);
        $this->assertSame([1, 0], [$answer['contentIndexPendingFileCount'] ?? null, $answer['contentWordsPendingFileCount'] ?? null], 'the words are indexed, the CONTENT task is owed');

        // the CONTENT task: the first 100 passages get their vectors in slices of 40, the rest is marked
        $this->runQueues();
        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertCount(151, $points);
        $this->assertSame(1 + self::MAX_DENSE_PASSAGES_PER_FILE, $this->countPointsWithDenseVector($points));
        $this->assertSame(1 + self::MAX_DENSE_PASSAGES_PER_FILE, $this->countEmbeddedTexts(), 'each vector made once');
        $this->assertSame(50, count(array_filter($points, static fn (array $point): bool => ($point['payload']['isDenseSkipped'] ?? false) === true)), 'passages past chunk.maxDensePerFile are marked, not owed');
        $this->assertSame(0, $this->countTasks());
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('handbook marker137'), null, $claims));
        $this->assertFalse(static::elements($answer['items'])[0]['isMeaningPending'] ?? null, 'marked passages past the limit are not owed');
        $this->assertSame(0, $answer['meaningPendingFileCount'] ?? null);
        $this->assertSame([0, 0], [$answer['contentIndexPendingFileCount'] ?? null, $answer['contentWordsPendingFileCount'] ?? null], 'nothing owed');

        // a reconcile embeds nothing
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->runQueues();
        $this->assertSame(1 + self::MAX_DENSE_PASSAGES_PER_FILE, $this->countEmbeddedTexts(), 'a reconcile makes no vector');
        $this->assertSame(1 + self::MAX_DENSE_PASSAGES_PER_FILE, $this->countPointsWithDenseVector($this->scrollPointsOfNode($driveNodeId)));

        // a new version with three changed passages: three vectors, the others taken from the previous version
        $this->uploadFile((int)$space['id'], 'handbook.md', static::buildPassagesText(150, 'handbook', [5, 6, 7]), $claims, ['expectedLatestVersionId' => $file['driveNode']['latestVersionId']], 'v2');
        $this->runQueues();
        $newTexts = array_slice($this->embedCountingDriveContentIndexService->countingDriveTextEmbedder->embeddedTexts, 1 + self::MAX_DENSE_PASSAGES_PER_FILE);
        $this->assertCount(3, $newTexts, 'only the changed passages are embedded: ' . json_encode($newTexts));
        foreach ($newTexts as $newText) {
            $this->assertStringContainsString('revised', $newText);
        }
        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertCount(151, $points);
        $this->assertSame(1 + self::MAX_DENSE_PASSAGES_PER_FILE, $this->countPointsWithDenseVector($points), 'the new version is complete');
    }

    public function testAnUploadOvertakesTheWaitingBackfill(): void
    {
        $space = $this->createSpace('fresh-first', ['fresh-first']);
        $claims = static::writerClaims('account:1', ['fresh-first']);
        $olderNodeIds = [];
        foreach (['alpha', 'beta', 'gamma'] as $word) {
            $olderNodeIds[] = (int)$this->uploadFile((int)$space['id'], $word . '.md', static::buildPassagesText(3, $word, []), $claims, [], $word)['driveNode']['id'];
        }
        $this->runQueues();
        // a backlog: the space indexed again (backfill), its jobs first in the queue
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->assertSame(3, $this->countTasks());
        $fresh = $this->uploadFile((int)$space['id'], 'fresh.md', static::buildPassagesText(3, 'fresh', []), $claims, [], 'fresh');
        $freshNodeId = (int)$fresh['driveNode']['id'];

        // the first job in the queue is a backfill's, it runs the upload (which asks for its text)
        $this->runNextIndexJob();
        $this->assertCount(1, $this->scrollPointsOfNode($freshNodeId), 'the upload is indexed by the first job');
        $this->assertSame(3, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL), 'the backfill still waits');
        // its text arrives: the file's task again ahead of the backfill, its passages by their words
        $this->runQueues(static fn (): bool => false, 'drive_derive');
        $this->runNextIndexJob();
        $this->assertCount(4, $this->scrollPointsOfNode($freshNodeId), 'the text result overtakes the backfill too');
        $this->assertSame(3, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL));
        $this->runQueues();
        $this->assertSame(0, $this->countTasks());
        foreach ($olderNodeIds as $olderNodeId) {
            $this->assertSame(4, count($this->scrollPointsOfNode($olderNodeId)), 'the backfill is done after it');
        }

        // without freshFirst the job runs its own task, in the queue's order
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.freshFirst', false);
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->getIndexTasksService()->writeTask((int)$space['id'], $freshNodeId);
        $this->runNextIndexJob();
        $this->assertSame(1, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_CHANGE), 'the change waits behind the job of the queue');
    }

    public function testAnOperatorIndexesChosenNodesAtOnce(): void
    {
        $space = $this->createSpace('reindex', ['reindex']);
        $claims = static::writerClaims('account:1', ['reindex']);
        $nodeIds = [];
        $folderId = 0;
        foreach (['one', 'two'] as $word) {
            $driveNode = $this->uploadFile((int)$space['id'], $word . '.md', static::buildPassagesText(3, $word, []), $claims, ['folderPath' => 'captioned'], $word)['driveNode'];
            $nodeIds[] = (int)$driveNode['id'];
            $folderId = (int)$driveNode['parentNodeId'];
        }
        $other = (int)$this->uploadFile((int)$space['id'], 'other.md', static::buildPassagesText(3, 'other', []), $claims, [], 'other')['driveNode']['id'];
        // the texts exist, nothing is indexed; the index tasks wait as a backlog
        $this->runQueues();
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->deleteQueuedJobs();
        $this->assertSame(3, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL));

        $commandTester = new CommandTester(new DriveIndexReindex());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--nodes' => [(string)$folderId], '--now' => true]));
        $this->assertStringContainsString('nothing left', $commandTester->getDisplay());
        foreach ($nodeIds as $nodeId) {
            $points = $this->scrollPointsOfNode($nodeId);
            $this->assertCount(4, $points, 'the files below the folder, at once');
            $this->assertSame(4, $this->countPointsWithDenseVector($points), 'with their vectors');
        }
        $this->assertSame(1, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL), 'the other file still waits');
        $this->assertSame(0, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_OPERATOR));

        // without --now: queued ahead of everything
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveIndexReindex()))->execute(['--nodes' => [(string)$other]]));
        $this->assertSame(1, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_OPERATOR));
        $this->assertSame(Command::FAILURE, (new CommandTester(new DriveIndexReindex()))->execute([]));
    }

    /**
     * A file indexed again keeps the vectors of its unchanged passages while its task runs (3.15.4): the NODE task
     * reads them from the index (`denseInputSha256`) when the object next to the blob is missing. Field: a reindex
     * wrote the passages by their words and the file was found only by a word, without similarity.
     */
    public function testAFileIndexedAgainKeepsTheVectorsOfItsUnchangedPassages(): void
    {
        $space = $this->createSpace('kept-vectors', ['kept-vectors']);
        $claims = static::writerClaims('account:1', ['kept-vectors']);
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'kept.md', static::buildPassagesText(3, 'kept', []), $claims, [], 'kept')['driveNode']['id'];
        $this->runQueues();
        $this->assertSame(4, $this->countPointsWithDenseVector($this->scrollPointsOfNode($driveNodeId)));
        $embeddedTextCount = $this->countEmbeddedTexts();
        // the vectors object next to the blob is gone (a credential without write, a text derived again)
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $storageKey = (string)$connection->fetchOne('SELECT b."storageKey" FROM "DriveBlobs" b JOIN "DriveFileVersions" v ON v."driveBlobId" = b."id" WHERE v."driveNodeId" = ? ORDER BY v."versionNumber" DESC LIMIT 1', [$driveNodeId]);
        $driveBlobsService->getObjectStorage()->deleteObject(DriveContentIndexService::buildEmbeddingsStorageKey($storageKey, DriveContentIndexSettings::fromConfig()->getEmbeddingProfileKey()));

        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveIndexReindex()))->execute(['--nodes' => [(string)$driveNodeId]]));
        $this->runNextIndexJob();
        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertCount(4, $points);
        $this->assertSame(4, $this->countPointsWithDenseVector($points), 'the NODE task kept every vector');
        $this->assertSame($embeddedTextCount, $this->countEmbeddedTexts(), 'nothing embedded again');
        $this->assertSame(0, $this->countTasksOfScope(DriveIndexTask::SCOPE_CONTENT), 'no vector owed');
    }

    /**
     * `--now` runs a named node's PENDING task whatever its attempts and back-off (a failed attempt in the queue's retry,
     * a task put back for a transient cause): it answered "0 tasks run … nothing left" for such tasks
     */
    public function testNowRunsANamedNodesTaskWhateverItsBackOff(): void
    {
        $space = $this->createSpace('reindex-backoff', ['reindex-backoff']);
        $claims = static::writerClaims('account:1', ['reindex-backoff']);
        $retriedNodeId = (int)$this->uploadFile((int)$space['id'], 'retried.md', static::buildPassagesText(3, 'retried', []), $claims, [], 'retried')['driveNode']['id'];
        $deferredNodeId = (int)$this->uploadFile((int)$space['id'], 'deferred.md', static::buildPassagesText(3, 'deferred', []), $claims, [], 'deferred')['driveNode']['id'];
        // the texts exist, nothing is indexed; the index tasks wait as a backlog
        $this->runQueues();
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->deleteQueuedJobs();
        $this->assertSame(2, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL));
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        // one in the queue's retry after a failed attempt, one put back for a transient cause until in an hour
        $connection->executeStatement('UPDATE "' . $tableName . '" SET "attempts" = 2, "lastErrorCode" = ? WHERE "driveNodeId" = ?', ['ENGINE_UNAVAILABLE', $retriedNodeId]);
        $connection->executeStatement('UPDATE "' . $tableName . '" SET "updated" = now() + interval \'1 hour\', "lastErrorCode" = ? WHERE "driveNodeId" = ?', ['EMBEDDER_UNAVAILABLE', $deferredNodeId]);
        $this->assertSame([], $this->getIndexTasksService()->findPendingTaskIds([$retriedNodeId, $deferredNodeId], DriveIndexTask::PRIORITY_OPERATOR), 'neither is due');

        $commandTester = new CommandTester(new DriveIndexReindex());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--nodes' => [$retriedNodeId . ',' . $deferredNodeId], '--now' => true]));
        $this->assertStringContainsString('nothing left', $commandTester->getDisplay());
        $this->assertStringNotContainsString('0 tasks run', $commandTester->getDisplay());
        foreach ([$retriedNodeId, $deferredNodeId] as $driveNodeId) {
            $this->assertCount(4, $this->scrollPointsOfNode($driveNodeId), 'indexed at once');
        }
        $this->assertSame(0, $this->countTasks());
    }

    public function testTheQueueWorksWithoutThePriorityColumn(): void
    {
        $space = $this->createSpace('no-priority', ['no-priority']);
        $claims = static::writerClaims('account:1', ['no-priority']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $connection->executeStatement('ALTER TABLE "' . $tableName . '" DROP COLUMN "priority"');
        try {
            $this->assertFalse($this->getIndexTasksService()->isPriorityColumnPresent());
            $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'plain.md', static::buildPassagesText(60, 'plain', []), $claims, [], 'plain')['driveNode']['id'];
            $this->getContentIndexService()->reconcile([(int)$space['id']]);
            $this->runQueues();
            $this->assertSame(0, $this->countTasks());
            $points = $this->scrollPointsOfNode($driveNodeId);
            $this->assertCount(61, $points);
            $this->assertSame(61, $this->countPointsWithDenseVector($points), 'facts first and its CONTENT task without the column');
            $this->assertSame('{"pendingChangeTasks":0}', json_encode(['pendingChangeTasks' => $this->getIndexTasksService()->countTasks()->pendingChangeCount]));
        } finally {
            $connection->executeStatement('ALTER TABLE "' . $tableName . '" ADD COLUMN IF NOT EXISTS "priority" integer NOT NULL DEFAULT 0');
        }
        $this->assertTrue($this->getIndexTasksService()->isPriorityColumnPresent());
    }

    /**
     * `$count` paragraphs of about 180 characters, each one passage with its own marker word; the paragraphs of
     * `$revisedPassageNumbers` read "revised" (a new version that changed them)
     *
     * @param int[] $revisedPassageNumbers
     */
    public static function buildPassagesText(int $count, string $word, array $revisedPassageNumbers): string
    {
        $paragraphs = [];
        for ($passageNumber = 0; $passageNumber < $count; $passageNumber++) {
            $verb = in_array($passageNumber, $revisedPassageNumbers, true) ? 'revised' : 'describes';
            $paragraphs[] = str_pad(ucfirst($word) . ' passage marker' . $passageNumber . ' ' . $verb . ' one step of the procedure in plain words', 180, ' and more words');
        }
        return implode("\n\n", $paragraphs);
    }

    /**
     * Runs `drive_derive` (first, as its own consumer would) and `drive_index` one job at a time in the queue's order
     * (`available_at`, `id`; the delay of a message ignored), the index jobs on the counting service; stops when the
     * queues are empty or `$stopAfterIndexJob` answers true
     */
    protected function runQueues(?callable $stopAfterIndexJob = null, string $onlyQueueName = ''): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        for ($jobNumber = 0; $jobNumber < 300; $jobNumber++) {
            foreach ($connection->fetchAllAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "available_at", "id"', ['drive_derive']) as $row) {
                $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
                $fields = static::decodeMessageFields((string)$row['body']);
                if (isset($fields['driveBlobId'])) {
                    $this->getDocumentTextService()->deriveTextOfBlob((int)$fields['driveBlobId'], (string)($fields['fileName'] ?? ''));
                }
            }
            if ($onlyQueueName === 'drive_derive') {
                return;
            }
            if (!$this->runNextIndexJob()) {
                return;
            }
            if ($stopAfterIndexJob !== null && $stopAfterIndexJob()) {
                return;
            }
        }
        $this->fail('the queues did not drain');
    }

    /** Runs the first `drive_index` job of the queue; false when there is none */
    protected function runNextIndexJob(): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $row = $connection->fetchAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "available_at", "id" LIMIT 1', ['drive_index']);
        if ($row === false) {
            return false;
        }
        $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
        $this->embedCountingDriveContentIndexService->runTaskById((int)(static::decodeMessageFields((string)$row['body'])['driveIndexTaskId'] ?? 0));
        return true;
    }

    protected function countEmbeddedTexts(): int
    {
        return count($this->embedCountingDriveContentIndexService->countingDriveTextEmbedder->embeddedTexts);
    }

    protected function countTasks(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '"');
    }

    protected function countTasksOfScope(string $scope): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "scope" = ?', [$scope]);
    }

    protected function countTasksOfPriority(int $priority): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "priority" = ?', [$priority]);
    }

    /** @param array<int, array<string, mixed>> $points */
    protected function countPointsWithDenseVector(array $points): int
    {
        return count(array_filter($points, static fn (array $point): bool => is_array($point['vector']['dense'] ?? null) && $point['vector']['dense'] !== []));
    }

    /** @return array<int, array<string, mixed>> the node's points with their dense vector, as Qdrant answers them (test-local) */
    protected function scrollPointsOfNode(int $driveNodeId): array
    {
        $tenantId = $this->getContentIndexService()->createContentIndex()->getTenantId();
        $collectionUrl = rtrim((string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME), '/') . '/collections/' . rawurlencode(DriveContentIndexSettings::fromConfig()->buildCollectionName($tenantId));
        $answer = file_get_contents($collectionUrl . '/points/scroll', false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['limit' => 1000, 'with_payload' => true, 'with_vector' => ['dense'], 'filter' => ['must' => [['key' => 'driveNodeId', 'match' => ['value' => $driveNodeId]]]]]),
        ]]));
        $decoded = json_decode((string)$answer, true);
        return is_array($decoded['result']['points'] ?? null) ? $decoded['result']['points'] : [];
    }

    protected function deleteQueuedJobs(): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" IN (?, ?)', ['drive_derive', 'drive_index']);
    }

    /** @return array<string, mixed> the fields of a queued message (test-local) */
    protected static function decodeMessageFields(string $body): array
    {
        $decoded = json_decode($body, true);
        return is_array($decoded['fields'] ?? null) ? $decoded['fields'] : (is_array($decoded) ? $decoded : []);
    }

    protected static function setEnvironmentValue(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    protected function getContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }

    protected function getIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }

    protected function getDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }
}

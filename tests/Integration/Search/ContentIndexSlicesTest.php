<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * A large file never holds `drive_index` (Qdrant, `DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`, the fake embedder): with
 * `maxPassagesPerTaskRun` 50 a file of 200 passages is indexed in four jobs, its progress stored next to the blob and
 * its task queued again behind the other jobs, so a second file is indexed between the slices; no passage of a half
 * file is searchable. A new version arriving mid-file replaces the old points only when it is complete: no stale point,
 * no duplicate. The queue is consumed in its own order (`available_at`, `id`), one job at a time, as one consumer does.
 */
class ContentIndexSlicesTest extends ServerApiTestCase
{
    public const int PASSAGES_PER_TASK_RUN = 50;

    protected string $collectionPrefix = '';

    /** @var array<int, array{driveNodeId: int, storedVectorCount: int, pointCount: int, isTaskLeft: bool}> one entry per index job (test-local log) */
    protected array $indexJobLog = [];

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
        // one passage per paragraph of the fixtures below
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.characters', 200);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.overlapPercent', 0);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.maxPassagesPerTaskRun', self::PASSAGES_PER_TASK_RUN);
        // the slices of 3.8.0 (no half file searchable, the queue's own order): facts-first and fresh-first are
        // ContentIndexPriorityTest's
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.factsFirst', false);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.freshFirst', false);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.maxDensePerFile', 0);
        $this->getContentIndexService()->provisionTenant();
        $this->deleteQueuedIndexJobs();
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

    public function testALargeFileIsIndexedInSlicesAndASecondFileBetweenThem(): void
    {
        $space = $this->createSpace('slices', ['slices']);
        $claims = static::writerClaims('account:1', ['slices']);
        $largeFile = $this->uploadFile((int)$space['id'], 'handbook.md', static::buildPassagesText(200, 'handbook'), $claims, [], 'large');
        $largeNodeId = (int)$largeFile['driveNode']['id'];
        // the large file holds the only consumer; a second file arrives while its first slice ran
        $this->consumeQueues(static fn (array $entry): bool => $entry['driveNodeId'] === $largeNodeId && $entry['storedVectorCount'] === self::PASSAGES_PER_TASK_RUN);
        $smallFile = $this->uploadFile((int)$space['id'], 'note.md', 'The courtyard gate is locked at nine in the evening.', $claims, [], 'small');
        $smallNodeId = (int)$smallFile['driveNode']['id'];

        $this->consumeQueues();

        $largeJobs = array_values(array_filter($this->indexJobLog, static fn (array $entry): bool => $entry['driveNodeId'] === $largeNodeId));
        $sliceCounts = array_values(array_unique(array_filter(array_column($largeJobs, 'storedVectorCount'), static fn (int $count): bool => $count > 0)));
        $this->assertSame([50, 100, 150, 200], $sliceCounts, 'four slices of at most 50 passages: ' . json_encode($this->indexJobLog));
        foreach ($largeJobs as $largeJob) {
            if ($largeJob['storedVectorCount'] < 200) {
                $this->assertLessThanOrEqual(1, $largeJob['pointCount'], 'no passage of a half file is in the index (at most its FACTS point)');
                if ($largeJob['storedVectorCount'] > 0) {
                    $this->assertTrue($largeJob['isTaskLeft'], 'the task stays while slices are owed');
                }
            }
        }
        $this->assertSame(201, $this->getContentIndexService()->createContentIndex()->countPointsOfNode($largeNodeId), 'FACTS and 200 CONTENT points once complete');

        $firstSlicePosition = $this->findFirstJobPosition($largeNodeId, static fn (array $entry): bool => $entry['storedVectorCount'] === 50);
        $lastSlicePosition = $this->findFirstJobPosition($largeNodeId, static fn (array $entry): bool => $entry['storedVectorCount'] === 200);
        $smallDonePosition = $this->findFirstJobPosition($smallNodeId, static fn (array $entry): bool => !$entry['isTaskLeft'] && $entry['pointCount'] > 0);
        $this->assertNotNull($smallDonePosition, json_encode($this->indexJobLog));
        $this->assertGreaterThan($firstSlicePosition, $smallDonePosition, 'the second file runs after the first slice');
        $this->assertLessThan($lastSlicePosition, $smallDonePosition, 'the second file is indexed before the large one is complete: ' . json_encode($this->indexJobLog));

        $points = $this->scrollPointsOfNode($largeNodeId);
        $this->assertCount(201, $points);
        $chunkNumbers = [];
        foreach ($points as $point) {
            $this->assertSame($this->getContentIndexService()->createContentIndex()->getTenantId(), $point['payload']['tenantId'] ?? null, 'every point carries its tenant');
            if (($point['payload']['kind'] ?? null) === 'CONTENT') {
                $chunkNumbers[] = (int)$point['payload']['chunkNumber'];
            }
        }
        sort($chunkNumbers);
        $this->assertSame(range(0, 199), $chunkNumbers, 'each passage once');

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('handbook passage marker173'), null, $claims));
        $this->assertSame('handbook.md', static::elements($answer['items'])[0]['name'] ?? null, json_encode($answer));
    }

    public function testANewVersionArrivingMidFileLeavesNoStalePointAndNoDuplicate(): void
    {
        $space = $this->createSpace('versions-mid-file', ['versions-mid-file']);
        $claims = static::writerClaims('account:1', ['versions-mid-file']);
        $firstVersion = $this->uploadFile((int)$space['id'], 'manual.md', static::buildPassagesText(200, 'oldmanual'), $claims, [], 'v1');
        $driveNodeId = (int)$firstVersion['driveNode']['id'];
        $this->consumeQueues(static fn (array $entry): bool => $entry['driveNodeId'] === $driveNodeId && $entry['storedVectorCount'] === self::PASSAGES_PER_TASK_RUN);
        $this->assertSame(1, $this->getContentIndexService()->createContentIndex()->countPointsOfNode($driveNodeId), 'mid-file: only the FACTS point of the text-less first run');

        $secondVersion = $this->uploadFile((int)$space['id'], 'manual.md', static::buildPassagesText(120, 'newmanual'), $claims, ['expectedLatestVersionId' => $firstVersion['driveNode']['latestVersionId']], 'v2');
        $this->assertSame($driveNodeId, (int)$secondVersion['driveNode']['id'], 'the same file, a new version');
        $secondBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = ?', [(int)$secondVersion['driveNode']['currentVersionId']]);
        $this->consumeQueues();

        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertCount(121, $points, 'FACTS and the 120 passages of the new version, nothing of the old');
        $chunkNumbers = [];
        foreach ($points as $point) {
            $this->assertSame($secondBlobId, (int)($point['payload']['driveBlobId'] ?? 0), 'every point is of the new version');
            if (($point['payload']['kind'] ?? null) === 'CONTENT') {
                $chunkNumbers[] = (int)$point['payload']['chunkNumber'];
            }
        }
        sort($chunkNumbers);
        $this->assertSame(range(0, 119), $chunkNumbers, 'each passage once');
        $oldAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('oldmanual marker150'), null, $claims));
        foreach (array_column(static::elements($oldAnswer['items']), 'passage') as $passage) {
            $this->assertStringNotContainsString('Oldmanual', (string)$passage, 'no passage of the old version');
        }

        // the same file indexed again (a reconcile): the stored vectors are complete, nothing changes
        $this->getContentIndexService()->reconcile([(int)$space['id']]);
        $this->consumeQueues();
        $this->assertCount(121, $this->scrollPointsOfNode($driveNodeId));
    }

    public function testIndexFileKeepsItsSignatureAndIndexesAFileWhole(): void
    {
        $space = $this->createSpace('whole-file', ['whole-file']);
        $claims = static::writerClaims('account:1', ['whole-file']);
        $file = $this->uploadFile((int)$space['id'], 'guide.md', static::buildPassagesText(200, 'guide'), $claims, [], 'whole');
        $driveNodeId = (int)$file['driveNode']['id'];
        // the job made its first slice; the method of 3.5.0 then makes the rest in one call
        $this->consumeQueues(static fn (array $entry): bool => $entry['driveNodeId'] === $driveNodeId && $entry['storedVectorCount'] === self::PASSAGES_PER_TASK_RUN);
        $this->assertSame(1, $this->getContentIndexService()->createContentIndex()->countPointsOfNode($driveNodeId));

        $driveContentIndexService = $this->getContentIndexService();
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        $driveNode = $driveNodesService->find($driveNodeId, false);
        $this->assertInstanceOf(DriveNode::class, $driveNode);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $answer = $driveContentIndexService->indexFile($driveNode, $driveContentIndexService->createContentIndex(), $driveContentIndexService->getSettings());
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->assertNull($answer, 'indexFile() answers nothing, as in 3.5.0');
        $this->assertSame(201, $driveContentIndexService->createContentIndex()->countPointsOfNode($driveNodeId), 'every passage in one call');
        $this->assertSame(200, $this->countStoredVectorsOfNode($driveNodeId));
        $this->deleteQueuedIndexJobs();
    }

    /** `$count` paragraphs of about 180 characters, each one passage, each with its own marker word */
    public static function buildPassagesText(int $count, string $word): string
    {
        $paragraphs = [];
        for ($passageNumber = 0; $passageNumber < $count; $passageNumber++) {
            $paragraphs[] = str_pad(ucfirst($word) . ' passage marker' . $passageNumber . ' describes one step of the procedure in plain words', 180, ' and more words');
        }
        return implode("\n\n", $paragraphs);
    }

    /**
     * Consumes `drive_derive` (first, as its own consumer would) and `drive_index` one job at a time in the queue's
     * order, logging each index job; stops when both queues are empty or `$stopAfter` matches a log entry.
     */
    protected function consumeQueues(?callable $stopAfter = null): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        for ($jobNumber = 0; $jobNumber < 200; $jobNumber++) {
            foreach ($connection->fetchAllAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "available_at", "id"', ['drive_derive']) as $row) {
                $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
                $fields = static::decodeMessageFields((string)$row['body']);
                if (isset($fields['driveBlobId'])) {
                    $this->getDocumentTextService()->deriveTextOfBlob((int)$fields['driveBlobId'], (string)($fields['fileName'] ?? ''));
                }
            }
            $row = $connection->fetchAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "available_at", "id" LIMIT 1', ['drive_index']);
            if ($row === false) {
                if ((int)$connection->fetchOne('SELECT count(*) FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_derive']) === 0) {
                    break;
                }
                continue;
            }
            $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
            $driveIndexTaskId = (int)(static::decodeMessageFields((string)$row['body'])['driveIndexTaskId'] ?? 0);
            $driveNodeId = (int)$connection->fetchOne('SELECT "driveNodeId" FROM "' . $tableName . '" WHERE "id" = ?', [$driveIndexTaskId]);
            $this->getContentIndexService()->runTaskById($driveIndexTaskId);
            if ($driveNodeId <= 0) {
                continue;
            }
            $entry = [
                'driveNodeId' => $driveNodeId,
                'storedVectorCount' => $this->countStoredVectorsOfNode($driveNodeId),
                'pointCount' => $this->getContentIndexService()->createContentIndex()->countPointsOfNode($driveNodeId),
                'isTaskLeft' => (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '" WHERE "id" = ?', [$driveIndexTaskId]) === 1,
            ];
            $this->indexJobLog[] = $entry;
            if ($stopAfter !== null && $stopAfter($entry)) {
                return;
            }
        }
        if ($stopAfter === null) {
            $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'), 'every index task is done: ' . json_encode($connection->fetchAllAssociative('SELECT * FROM "' . $tableName . '"')));
        }
    }

    protected function findFirstJobPosition(int $driveNodeId, callable $matches): ?int
    {
        foreach ($this->indexJobLog as $position => $entry) {
            if ($entry['driveNodeId'] === $driveNodeId && $matches($entry)) {
                return $position;
            }
        }
        return null;
    }

    /** The vectors in the stored `EMBEDDINGS` object of the node's current blob (0 without one) */
    protected function countStoredVectorsOfNode(int $driveNodeId): int
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $storageKey = (string)$connection->fetchOne(
            'SELECT "blob"."storageKey" FROM "DriveNodes" AS "node" JOIN "DriveFileVersions" AS "version" ON "version"."id" = "node"."currentVersionId" '
            . 'JOIN "DriveBlobs" AS "blob" ON "blob"."id" = "version"."driveBlobId" WHERE "node"."id" = ?',
            [$driveNodeId]
        );
        if ($storageKey === '') {
            return 0;
        }
        $settings = DriveContentIndexSettings::fromConfig();
        $stored = json_decode((string)$this->getBlobsService()->getObjectStorage()->getObjectContent(DriveContentIndexService::buildEmbeddingsStorageKey($storageKey, $settings->getEmbeddingProfileKey())), true);
        return is_array($stored['vectors'] ?? null) ? count($stored['vectors']) : 0;
    }

    /** @return array<int, array<string, mixed>> the node's points as Qdrant answers them (test-local) */
    protected function scrollPointsOfNode(int $driveNodeId): array
    {
        $tenantId = $this->getContentIndexService()->createContentIndex()->getTenantId();
        $collectionUrl = rtrim((string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME), '/') . '/collections/' . rawurlencode(DriveContentIndexSettings::fromConfig()->buildCollectionName($tenantId));
        $answer = file_get_contents($collectionUrl . '/points/scroll', false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['limit' => 1000, 'with_payload' => true, 'with_vector' => false, 'filter' => ['must' => [['key' => 'driveNodeId', 'match' => ['value' => $driveNodeId]]]]]),
        ]]));
        $decoded = json_decode((string)$answer, true);
        return is_array($decoded['result']['points'] ?? null) ? $decoded['result']['points'] : [];
    }

    protected function deleteQueuedIndexJobs(): void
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

    protected function getDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }

    protected function getBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}

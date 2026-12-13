<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Tests\CloudDriveServer\Support\FakeEmbedderTestServer;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * The search lane of the content index on a real Qdrant (`DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`) with an
 * OpenAI-compatible embedder over HTTP (FakeEmbedderTestServer): the query vectors go to the query embedder; a query
 * embedder that does not answer within the meaning deadline costs the search the deadline, never more, and the answer
 * comes by words and name with the reason; one query vector per request across spaces; a hit without a shared content
 * word is matched by MEANING (function words never count); a file found only by the meaning of its description needs
 * the floor, comes after the other hits and shows its description as match line.
 */
class ContentSearchLaneTest extends ServerApiTestCase
{
    protected string $collectionPrefix = '';

    protected ?FakeEmbedderTestServer $fakeEmbedderTestServer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $qdrantUrl = (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME);
        if ($qdrantUrl === '' || @file_get_contents(rtrim($qdrantUrl, '/') . '/collections') === false) {
            $this->markTestSkipped('Needs a Qdrant (' . ContentSearchTest::QDRANT_URL_TEST_ENV_NAME . ').');
        }
        $this->fakeEmbedderTestServer = new FakeEmbedderTestServer();
        $this->fakeEmbedderTestServer->start();
        $this->collectionPrefix = 'test' . bin2hex(random_bytes(4));
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, $qdrantUrl);
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_URL_ENV_NAME, $this->fakeEmbedderTestServer->baseUrl);
        // query vectors on a lane of their own (same model, same vectors), told apart by their path
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, $this->fakeEmbedderTestServer->buildSlowBaseUrl(0));
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.engine', DriveContentIndexSettings::ENGINE_QDRANT);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.collectionPrefix', $this->collectionPrefix);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_OPEN_AI_COMPATIBLE);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.denseScoreThreshold', 0.05);
        $this->getContentIndexService()->provisionTenant();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->collectionPrefix !== '') {
                static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME));
                $this->getContentIndexService()->dropTenant();
            }
        } finally {
            $this->fakeEmbedderTestServer?->stop();
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
            foreach ([DriveContentIndexSettings::QDRANT_URL_ENV_NAME, DriveContentIndexSettings::EMBEDDER_URL_ENV_NAME, DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME] as $envName) {
                static::setEnvironmentValue($envName, null);
            }
            parent::tearDown();
        }
    }

    public function testAHitWithoutASharedContentWordIsMatchedByMeaning(): void
    {
        $space = $this->createSpace('meaning', ['meaning']);
        $claims = static::writerClaims('account:1', ['meaning']);
        $this->uploadFile((int)$space['id'], 'aktion.md', 'Die Frühjahrsaktion und der Hauptpreis wird unter allen Teilnehmern verlost.', $claims, [], 'meaning');
        $this->runIndexJobs();

        // the query shares only function words with the passage: no word match, a meaning match
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('die und der Frühling gewinnen'), null, $claims));
        $items = static::elements($answer['items']);
        $this->assertSame('aktion.md', $items[0]['name'] ?? null, json_encode($answer));
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_MEANING, $items[0]['matchedBy']);
        $this->assertStringContainsString('Hauptpreis', (string)$items[0]['passage']);
        if (property_exists(DriveNodeListItem::class, 'meaningSimilarity')) {
            // the raw cosine similarity, not the fused rank score: per hit and over the candidates on the answer
            $this->assertIsFloat($items[0]['meaningSimilarity'] ?? null, json_encode($items[0]));
            $this->assertGreaterThan(0.0, $items[0]['meaningSimilarity']);
            $this->assertLessThanOrEqual(1.0, $items[0]['meaningSimilarity']);
            $this->assertSame($items[0]['meaningSimilarity'], $answer['bestMeaningSimilarity'] ?? null);
            $this->assertSame($answer['bestMeaningSimilarity'], $answer['meaningSimilarityAtRank5'] ?? null, 'one candidate: the fifth best is the last one');
        }

        $wordsAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('der Hauptpreis'), null, $claims));
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_WORDS, static::elements($wordsAnswer['items'])[0]['matchedBy'] ?? null, 'a shared content word is a word match');
    }

    public function testASlowQueryEmbedderCostsTheDeadlineAndTheSearchAnswersByWords(): void
    {
        $space = $this->createSpace('deadline', ['deadline']);
        $claims = static::writerClaims('account:1', ['deadline']);
        $uploaded = $this->uploadFile((int)$space['id'], 'pump.md', 'The heat pump in the basement needs maintenance every spring.', $claims, [], 'deadline');
        $this->runIndexJobs();
        // the query embedder is busy (an index batch ahead of it) for 3 s; the deadline is 500 ms
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, $this->fakeEmbedderTestServer->buildSlowBaseUrl(3000));
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningDeadlineMilliseconds', 500);

        $startedAt = microtime(true);
        $driveContentSearchPage = $this->getContentSearchService()->searchContentPage('heat pump', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $elapsedSeconds = microtime(true) - $startedAt;
        $this->assertNotNull($driveContentSearchPage, 'the search never fails for the meaning part');
        $this->assertLessThan(2.5, $elapsedSeconds, 'one attempt, cut at the deadline');
        $this->assertTrue($driveContentSearchPage->meaningSkipped);
        $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_DEADLINE, $driveContentSearchPage->meaningSkippedReason);
        $this->assertFalse($driveContentSearchPage->isMeaningSearchAvailable);
        $hit = $driveContentSearchPage->hits->findHitOfNode((int)$uploaded['driveNode']['id']);
        $this->assertNotNull($hit, 'found by its words');
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_WORDS, $hit->matchedBy);
        $this->assertSame(DriveContentSearchHit::MATCHED_PART_PASSAGE, $hit->matchedPart);

        $response = $this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('heat pump'), null, $claims);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['pump.md'], array_column(static::elements(static::json($response)['items']), 'name'));
        $this->assertFalse(static::json($response)['isMeaningSearchAvailable']);
        if (property_exists(DriveCrossSpaceSearchGetResponseDto::class, 'meaningSkipped')) {
            // a client release that declares the fields: the answer says the meaning part was skipped, and why
            $this->assertTrue(static::json($response)['meaningSkipped'] ?? null, json_encode(static::json($response)));
            $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_DEADLINE, static::json($response)['meaningSkippedReason'] ?? null);
        }
        if (property_exists(DriveNodeListItem::class, 'matchedPart')) {
            $this->assertSame(DriveContentSearchHit::MATCHED_PART_PASSAGE, static::elements(static::json($response)['items'])[0]['matchedPart'] ?? null);
        }
    }

    public function testTheFirstQueryAfterAnIdleEmbedderWaitsForTheModelOnce(): void
    {
        $space = $this->createSpace('cold', ['cold']);
        $claims = static::writerClaims('account:1', ['cold']);
        $this->uploadFile((int)$space['id'], 'pump.md', 'The heat pump in the basement needs maintenance every spring.', $claims, [], 'cold');
        $this->runIndexJobs();
        // a model that loads for 1.5 s on every call; the deadline is 500 ms, the cold deadline 4 s
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, $this->fakeEmbedderTestServer->buildSlowBaseUrl(1500));
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningDeadlineMilliseconds', 500);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningColdAfterIdleSeconds', 300);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningColdDeadlineMilliseconds', 4000);
        $settings = DriveContentIndexSettings::fromConfig();
        $lastAnswerCacheKey = DriveContentIndexService::QUERY_EMBEDDER_LAST_ANSWER_KEY_PREFIX . DriveContentIndexService::buildEmbedderRateKey(DriveContentIndexSettings::findQueryEmbedderUrl(), $settings->getEmbeddingProfileKey());
        Cache::instance()->delete($lastAnswerCacheKey);
        $driveContentIndexService = $this->getContentIndexService();
        $this->assertTrue($driveContentIndexService->isQueryEmbedderCold($lastAnswerCacheKey, $settings), 'no answer known: cold');

        $first = $this->getContentSearchService()->searchContentPage('heat pump basement', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $this->assertNotNull($first);
        $this->assertFalse($first->meaningSkipped, 'the cold query waited for the model: ' . (string)$first->meaningSkippedReason);
        $this->assertTrue($first->isMeaningSearchAvailable);
        $this->assertFalse($driveContentIndexService->isQueryEmbedderCold($lastAnswerCacheKey, $settings), 'warm after the answer');

        // warm: the next new query has the normal deadline again
        $second = $this->getContentSearchService()->searchContentPage('maintenance spring', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $this->assertTrue($second->meaningSkipped);
        $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_DEADLINE, $second->meaningSkippedReason);
    }

    public function testARefusingQueryEmbedderAnswersByWordsAtOnceAndIsPausedWithoutRetry(): void
    {
        $space = $this->createSpace('refused', ['refused']);
        $claims = static::writerClaims('account:1', ['refused']);
        $uploaded = $this->uploadFile((int)$space['id'], 'pump.md', 'The heat pump in the basement needs maintenance every spring.', $claims, [], 'refused');
        $this->runIndexJobs();
        // field finding: the query embedder answered 400
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, $this->fakeEmbedderTestServer->buildStatusBaseUrl(400));
        $startedAt = microtime(true);
        $driveContentSearchPage = $this->getContentSearchService()->searchContentPage('refused heat pump', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $this->assertLessThan(1.0, microtime(true) - $startedAt, 'a refusal is not waited for');
        $this->assertNotNull($driveContentSearchPage);
        $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE, $driveContentSearchPage->meaningSkippedReason);
        $this->assertNotNull($driveContentSearchPage->hits->findHitOfNode((int)$uploaded['driveNode']['id']), 'found by its words');
        $refusedRequestCount = fn (): int => count(array_filter($this->fakeEmbedderTestServer->findRequestPaths(), static fn (string $path): bool => str_starts_with($path, '/status-400/')));
        $this->assertSame(1, $refusedRequestCount(), 'one attempt, no retry');
        // another query within the pause: words only, no request at all
        $otherPage = $this->getContentSearchService()->searchContentPage('basement maintenance', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE, $otherPage?->meaningSkippedReason);
        $this->assertSame(1, $refusedRequestCount(), 'paused after the refusal');
    }

    public function testOneQueryVectorPerRequestAcrossSpaces(): void
    {
        $claims = static::writerClaims('account:1', ['lane-a', 'lane-b', 'lane-c']);
        foreach (['lane-a', 'lane-b', 'lane-c'] as $spaceKey) {
            $space = $this->createSpace($spaceKey, [$spaceKey]);
            $this->uploadFile((int)$space['id'], $spaceKey . '.md', 'Bicycle racks for the ' . $spaceKey . ' courtyard.', $claims, [], $spaceKey);
        }
        $this->runIndexJobs();
        $indexRequestCount = count(array_filter($this->fakeEmbedderTestServer->findRequestPaths(), static fn (string $path): bool => $path === '/v1/embeddings'));
        $this->assertGreaterThan(1, $indexRequestCount, 'the index jobs use the index embedder');
        $this->assertSame([], $this->findQueryRequestPaths(), 'no query vector yet');

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('bicycle racks courtyard'), null, $claims));
        $this->assertCount(3, static::elements($answer['items']), json_encode($answer));
        $this->assertCount(1, $this->findQueryRequestPaths(), 'one query vector for three spaces, on the query embedder');
    }

    public function testAFileFoundOnlyByTheMeaningOfItsDescriptionNeedsTheFloorAndComesLast(): void
    {
        $space = $this->createSpace('facts', ['facts']);
        $claims = static::writerClaims('account:1', ['facts']);
        $photo = $this->uploadFile((int)$space['id'], 'img-2041.jpg', random_bytes(64), $claims, [], 'photo');
        $invitation = $this->uploadFile((int)$space['id'], 'einladung.md', 'Die Sommerparty und der Grillabend im Hof.', $claims, [], 'invite');
        $photoNodeId = (int)$photo['driveNode']['id'];
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['Die und der Gartenfest', $photoNodeId]);
        $this->getIndexTasksService()->writeTask((int)$space['id'], $photoNodeId);
        $this->runIndexJobs();
        $query = 'die und der Sommerparty';

        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.factsMeaningScoreFloor', 0.0);
        if (property_exists(DriveNodeListItem::class, 'isBelowCut')) {
            // with the quality cut the weak meaning hit (far below the passage hit's meaning) is left out and counted
            $cutAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode($query), null, $claims));
            $this->assertSame(['einladung.md'], array_column(static::elements($cutAnswer['items']), 'name'), json_encode($cutAnswer));
            $this->assertSame(1, $cutAnswer['belowCutCount']);
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.enabled', false);
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode($query), null, $claims));
        $items = static::elements($answer['items']);
        $this->assertSame(['einladung.md', 'img-2041.jpg'], array_column($items, 'name'), 'the facts-only meaning hit after the passage hit: ' . json_encode($answer));
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_MEANING, $items[1]['matchedBy']);
        $this->assertSame('Die und der Gartenfest', $items[1]['passage'], 'its description is its match line');
        $driveContentSearchPage = $this->getContentSearchService()->searchContentPage($query, new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        $this->assertSame(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, $driveContentSearchPage->hits->findHitOfNode($photoNodeId)?->matchedPart);
        $this->assertSame(DriveContentSearchHit::MATCHED_PART_PASSAGE, $driveContentSearchPage->hits->findHitOfNode((int)$invitation['driveNode']['id'])?->matchedPart);

        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.factsMeaningScoreFloor', 0.99);
        $flooredAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode($query), null, $claims));
        $this->assertSame(['einladung.md'], array_column(static::elements($flooredAnswer['items']), 'name'), 'below the floor a facts-only meaning hit is no hit');
    }

    /** @return string[] the requests of the query embedder lane */
    protected function findQueryRequestPaths(): array
    {
        return array_values(array_filter($this->fakeEmbedderTestServer->findRequestPaths(), static fn (string $path): bool => str_starts_with($path, '/slow-0/')));
    }

    /** Runs the index jobs and the text jobs they ask for until no task is left */
    protected function runIndexJobs(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        for ($round = 0; $round < 6; $round++) {
            $taskIds = $connection->fetchFirstColumn('SELECT "id" FROM "' . $tableName . '" WHERE "state" <> ? ORDER BY "id"', ['FAILED']);
            if ($taskIds === []) {
                break;
            }
            foreach ($taskIds as $taskId) {
                $this->getContentIndexService()->runTaskById((int)$taskId);
            }
            foreach ($connection->fetchAllAssociative('SELECT "body" FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_derive']) as $row) {
                $body = json_decode((string)$row['body'], true);
                $fields = is_array($body['fields'] ?? null) ? $body['fields'] : (is_array($body) ? $body : []);
                if (isset($fields['driveBlobId'])) {
                    $this->getDocumentTextService()->deriveTextOfBlob((int)$fields['driveBlobId'], (string)($fields['fileName'] ?? ''));
                }
            }
            $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" IN (?, ?)', ['drive_derive', 'drive_index']);
        }
        $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'), 'every index task is done: ' . json_encode($connection->fetchAllAssociative('SELECT * FROM "' . $tableName . '"')));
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

    protected function getContentSearchService(): DriveContentSearchService
    {
        /** @var DriveContentSearchService $driveContentSearchService */
        $driveContentSearchService = DDDService::instance()->getService(DriveContentSearchService::class);
        return $driveContentSearchService;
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

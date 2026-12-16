<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\SlowTextReadsDriveContentSearchService;
use DDD\Tests\CloudDriveServer\Support\SlowTextReadsDriveDocumentTextService;

/**
 * The passages stage under load (3.16.1) on a real Qdrant (`DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`): a page of 100
 * hits in large generated HTML and JSON files with very long lines gets its passages well within the budget; a slow
 * store costs the page its passages after `search.passagesBudgetMilliseconds`, never its hits (each such hit carries
 * `passageOmittedReason` BUDGET, the answer `skippedStages` PASSAGES); a request whose deadline is spent reads no text.
 */
class ContentSearchPassagesBudgetTest extends ServerApiTestCase
{
    /** Files of the page fixture: half HTML, half JSON, 50 to 350 KB each */
    public const int LARGE_FILE_COUNT = 100;

    /** The bound of the passages stage of the 100 hits on CI (the field took 28 s; the budget is 1 s) */
    public const int PASSAGES_STAGE_BOUND_MILLISECONDS = 2000;

    protected string $collectionPrefix = '';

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
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
            static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, null);
            parent::tearDown();
        }
    }

    public function testAPageOfLargeTextFilesGetsItsPassagesWithinTheBound(): void
    {
        $space = $this->createSpace('large-texts', ['large-texts']);
        $claims = static::writerClaims('account:1', ['large-texts']);
        $this->uploadLargeTextFiles((int)$space['id'], $claims, static::LARGE_FILE_COUNT);
        // every hit of the page gets its passage (the default is the first 20)
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.passageHitsPerPage', 0);

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=report&limit=100&spaceIds=' . $space['id'], null, $claims));
        $items = static::elements($answer['items']);
        $passagesMilliseconds = static::findStageMilliseconds((string)($answer['searchTimings'] ?? ''), 'content-passages');
        fwrite(STDERR, sprintf("\n[passages fixture] %d hits, content-passages %d ms (%s)\n", count($items), $passagesMilliseconds, $answer['searchTimings'] ?? ''));
        $this->assertCount(static::LARGE_FILE_COUNT, $items, 'every file holding the word is a hit');
        $this->assertLessThan(static::PASSAGES_STAGE_BOUND_MILLISECONDS, $passagesMilliseconds, (string)($answer['searchTimings'] ?? ''));
        foreach ($items as $item) {
            $this->assertTrue(($item['passage'] ?? null) !== null || in_array($item['passageOmittedReason'] ?? null, DriveContentSearchHit::PASSAGE_OMITTED_REASONS, true), json_encode($item));
        }
        $withPassage = array_filter($items, static fn (array $item): bool => ($item['passage'] ?? null) !== null);
        $this->assertNotEmpty($withPassage);
        // the answer names PASSAGES only when an item it shows came without its passage for the time (3.20.1)
        $budgetItems = array_filter($items, static fn (array $item): bool => ($item['passageOmittedReason'] ?? null) === DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET);
        $this->assertSame($budgetItems !== [], in_array(DriveSearchService::SKIPPED_STAGE_PASSAGES, (array)($answer['skippedStages'] ?? []), true), json_encode($answer['skippedStages'] ?? null));
        foreach ($withPassage as $item) {
            $this->assertLessThan(DriveContentSearchService::PASSAGE_CHARACTERS + 100, mb_strlen((string)$item['passage']));
        }

        // the default (passages of the first 20): the others are marked PAGE_LIMIT, never dropped
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.passageHitsPerPage', 20);
        $limitedItems = static::elements(static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=report&limit=100&spaceIds=' . $space['id'], null, $claims))['items']);
        $this->assertCount(static::LARGE_FILE_COUNT, $limitedItems);
        $this->assertSame(array_fill(0, static::LARGE_FILE_COUNT - 20, DriveContentSearchHit::PASSAGE_OMITTED_REASON_PAGE_LIMIT), array_column(array_slice($limitedItems, 20), 'passageOmittedReason'));
    }

    public function testASlowStoreCostsPassagesNeverHits(): void
    {
        $space = $this->createSpace('slow-store', ['slow-store']);
        $claims = static::writerClaims('account:1', ['slow-store']);
        $this->uploadLargeTextFiles((int)$space['id'], $claims, 12);
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.passageHitsPerPage', 0);
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.passagesBudgetMilliseconds', 600);
        $fastPage = $this->getContentSearchService()->searchContentPage('report', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 50);

        // every read of a stored text takes 250 ms (the field's store took seconds): within 600 ms about two are read
        $slowDriveDocumentTextService = new SlowTextReadsDriveDocumentTextService(250_000);
        $slowSearchService = new SlowTextReadsDriveContentSearchService($slowDriveDocumentTextService);
        $startedAt = hrtime(true);
        $slowPage = $slowSearchService->searchContentPage('report', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 50);
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        $this->assertNotNull($fastPage);
        $this->assertNotNull($slowPage);
        $this->assertSame(12, $fastPage->hits->count());
        $fastNodeIds = array_map(static fn (DriveContentSearchHit $hit): int => $hit->driveNodeId, $fastPage->hits->getElements());
        $slowNodeIds = array_map(static fn (DriveContentSearchHit $hit): int => $hit->driveNodeId, $slowPage->hits->getElements());
        sort($fastNodeIds);
        sort($slowNodeIds);
        $this->assertSame($fastNodeIds, $slowNodeIds, 'the same hits');
        $omittedReasons = array_map(static fn (DriveContentSearchHit $hit): ?string => $hit->passageOmittedReason, $slowPage->hits->getElements());
        $this->assertGreaterThanOrEqual(8, count(array_keys($omittedReasons, DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET, true)), json_encode($omittedReasons));
        $this->assertLessThanOrEqual(4, $slowDriveDocumentTextService->windowReadCount, 'reading stops at the budget (a window per hit)');
        $this->assertLessThanOrEqual(6, $slowDriveDocumentTextService->readCount, 'the further matches read within their own budget');
        $this->assertContains(DriveSearchService::SKIPPED_STAGE_PASSAGES, $slowPage->skippedStages);
        $this->assertLessThan(600 + 250 + 1500, static::findStageMilliseconds($slowPage->phaseTimings, 'passages'), $slowPage->phaseTimings);
        $this->assertLessThan(10000, $elapsedMilliseconds);
        foreach ($fastPage->hits->getElements() as $driveContentSearchHit) {
            $this->assertNotNull($driveContentSearchHit->passage, 'the fast store gives every passage');
            $this->assertNull($driveContentSearchHit->passageOmittedReason);
        }
    }

    /**
     * 3.20.0: every passage of a first and a continued page comes from its window (one small read per hit, no text's
     * start), the same passage, page and line as from the whole text; an index point written before 3.20.0 (no
     * window) still gets its passage from the text's start
     */
    public function testPassagesComeFromTheirWindowsOnTheFirstAndTheContinuedPage(): void
    {
        $space = $this->createSpace('windows', ['windows']);
        $claims = static::writerClaims('account:1', ['windows']);
        $this->uploadLargeTextFiles((int)$space['id'], $claims, 30);
        $countingDriveDocumentTextService = new SlowTextReadsDriveDocumentTextService(0);
        $countingSearchService = new SlowTextReadsDriveContentSearchService($countingDriveDocumentTextService);
        foreach ([0, 15] as $offset) {
            $windowReadsBefore = $countingDriveDocumentTextService->windowReadCount;
            $driveContentSearchPage = $countingSearchService->searchContentPage('report', new DriveNodeListQuery(), [(int)$space['id']], [], $offset, 15);
            $this->assertSame(15, $driveContentSearchPage->hits->count());
            $this->assertNotContains(DriveSearchService::SKIPPED_STAGE_PASSAGES, $driveContentSearchPage->skippedStages);
            foreach ($driveContentSearchPage->run->candidates->getElements() as $driveContentSearchCandidate) {
                $driveContentSearchHit = $driveContentSearchCandidate->hit;
                if (!$driveContentSearchPage->hits->contains($driveContentSearchHit)) {
                    continue;
                }
                $this->assertNotNull($driveContentSearchHit->passage, 'page at ' . $offset . ': every hit has its passage');
                $this->assertNull($driveContentSearchHit->passageOmittedReason);
                // the passage and line the whole stored text gives for the same point
                $payload = $driveContentSearchCandidate->indexHit->payload;
                $this->assertTrue($payload->hasPassageWindow());
                $wholeText = $this->getDocumentTextService()->findTextOfBlob($driveContentSearchPage->run->currentBlobsByNodeId[$driveContentSearchHit->driveNodeId]);
                $this->assertSame($wholeText->findPassage((int)$payload->textStart, (int)$payload->textLength, DriveContentSearchService::PASSAGE_CHARACTERS), $driveContentSearchHit->passage);
                $this->assertSame($wholeText->findLineOfOffset((int)$payload->textStart), $driveContentSearchHit->line);
                $this->assertNull($driveContentSearchHit->page, 'a text of one page names its line, not its page');
            }
            $this->assertSame(15, $countingDriveDocumentTextService->windowReadCount - $windowReadsBefore, 'page at ' . $offset . ': one window read per hit');
        }

        // the points as written before 3.20.0: no window, the text's start is read as before
        $this->removePassageWindowsFromIndex();
        $olderPointsDriveDocumentTextService = new SlowTextReadsDriveDocumentTextService(0);
        $olderPointsSearchService = new SlowTextReadsDriveContentSearchService($olderPointsDriveDocumentTextService);
        foreach ([0, 15] as $offset) {
            $driveContentSearchPage = $olderPointsSearchService->searchContentPage('report', new DriveNodeListQuery(), [(int)$space['id']], [], $offset, 15);
            $this->assertSame(15, $driveContentSearchPage->hits->count());
            foreach ($driveContentSearchPage->hits->getElements() as $driveContentSearchHit) {
                $this->assertNotNull($driveContentSearchHit->passage);
            }
        }
        $this->assertSame(0, $olderPointsDriveDocumentTextService->windowReadCount);
        $this->assertGreaterThanOrEqual(30, $olderPointsDriveDocumentTextService->readCount, 'every hit reads its text\'s start');
    }

    /** Removes the passage windows from every point of the test's collections (points as written before 3.20.0) */
    protected function removePassageWindowsFromIndex(): void
    {
        $qdrantUrl = rtrim((string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME), '/');
        $collections = json_decode((string)file_get_contents($qdrantUrl . '/collections'), true)['result']['collections'] ?? [];
        $removed = 0;
        foreach ($collections as $collection) {
            if (!str_starts_with((string)$collection['name'], $this->collectionPrefix . '_')) {
                continue;
            }
            $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode([
                'keys' => ['passageWindowByteStart', 'passageWindowByteLength', 'passageWindowTextStart', 'passageWindowSha256', 'passageLine', 'isPassageReadByOcr'],
                'filter' => ['must' => []],
            ])]]);
            $this->assertNotFalse(file_get_contents($qdrantUrl . '/collections/' . $collection['name'] . '/points/payload/delete?wait=true', false, $context));
            $removed++;
        }
        $this->assertGreaterThan(0, $removed);
    }

    public function testASpentDeadlineReadsNoTextAndKeepsEveryHit(): void
    {
        $space = $this->createSpace('deadline', ['deadline']);
        $claims = static::writerClaims('account:1', ['deadline']);
        $this->uploadLargeTextFiles((int)$space['id'], $claims, 6);
        $driveContentSearchService = $this->getContentSearchService();
        $searchDeadlineBefore = $driveContentSearchService->enableSearchDeadline(hrtime(true));
        try {
            $driveContentSearchPage = $driveContentSearchService->searchContentPage('report', new DriveNodeListQuery(), [(int)$space['id']], [], 0, 20);
        } finally {
            $driveContentSearchService->restoreSearchDeadline($searchDeadlineBefore);
        }
        $this->assertSame(6, $driveContentSearchPage->hits->count());
        foreach ($driveContentSearchPage->hits->getElements() as $driveContentSearchHit) {
            $this->assertNull($driveContentSearchHit->passage);
            $this->assertSame(DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET, $driveContentSearchHit->passageOmittedReason);
        }
        $this->assertContains(DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES, $driveContentSearchPage->skippedStages);

        // the route takes the deadline (clamped to 500 ms): the answer comes with its hits
        $answer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=report&deadlineMilliseconds=1', null, $claims));
        $this->assertCount(6, static::elements($answer['items']));
        $crossSpaceAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=report&deadlineMilliseconds=5000&spaceIds=' . $space['id'], null, $claims));
        $this->assertCount(6, static::elements($crossSpaceAnswer['items']));
    }

    /**
     * Neutral generated web downloads: HTML on one very long line and minified JSON, 50 to 350 KB, the word "report"
     * at the start, in the middle and near the end
     *
     * @param array<string, mixed> $claims
     */
    protected function uploadLargeTextFiles(int $driveSpaceId, array $claims, int $fileCount): void
    {
        for ($fileNumber = 0; $fileNumber < $fileCount; $fileNumber++) {
            $targetBytes = 50_000 + (int)(($fileNumber * 7919) % 300_000);
            $isHtml = $fileNumber % 2 === 0;
            $content = $isHtml ? static::buildLongLineHtml($targetBytes, $fileNumber) : static::buildMinifiedJson($targetBytes, $fileNumber);
            $this->uploadFile($driveSpaceId, sprintf('download-%03d.%s', $fileNumber, $isHtml ? 'html' : 'json'), $content, $claims, [], 'large' . $fileNumber);
        }
        $this->runIndexJobs();
    }

    public static function buildLongLineHtml(int $targetBytes, int $seed): string
    {
        $words = ['alpha', 'orbit', 'meadow', 'copper', 'lantern', 'harbor', 'violet', 'summit', 'quartz', 'ember'];
        $html = '<!DOCTYPE html><html><head><title>Page ' . $seed . '</title></head><body><div class="intro">The yearly report opens here.</div>';
        $index = $seed;
        while (strlen($html) < $targetBytes) {
            $index++;
            $html .= '<span class="c' . ($index % 7) . '" data-k="' . $words[$index % 10] . '">' . $words[($index * 3) % 10] . ' ' . $words[($index * 7) % 10] . '</span>';
            if ($index % 2000 === 0) {
                $html .= '<p>A report section in the middle.</p>';
            }
        }
        return $html . '<footer>End of the report.</footer></body></html>';
    }

    public static function buildMinifiedJson(int $targetBytes, int $seed): string
    {
        $words = ['alpha', 'orbit', 'meadow', 'copper', 'lantern', 'harbor', 'violet', 'summit', 'quartz', 'ember'];
        $entries = ['{"title":"report of the year","n":' . $seed . '}'];
        $index = $seed;
        $length = 0;
        while ($length < $targetBytes) {
            $index++;
            $entry = '{"k":"' . $words[$index % 10] . '","v":' . (($index * 2654435761) % 1000003) . ',"t":"' . $words[($index * 3) % 10] . ' ' . $words[($index * 7) % 10] . '"}';
            if ($index % 1500 === 0) {
                $entry = '{"k":"note","t":"see the report below"}';
            }
            $entries[] = $entry;
            $length += strlen($entry) + 1;
        }
        return '{"items":[' . implode(',', $entries) . ']}';
    }

    /** The milliseconds of a stage in a `Server-Timing` value (`content-passages;dur=12`) or a phase line (`passages=12`); 0 when absent */
    public static function findStageMilliseconds(string $timings, string $stageName): int
    {
        if (preg_match('/(?:^|[\s,])' . preg_quote($stageName, '/') . '(?:;dur=|=)(\d+)/', $timings, $matches) === 1) {
            return (int)$matches[1];
        }
        return 0;
    }

    /** Runs the index jobs and the text jobs they ask for until no task is left */
    protected function runIndexJobs(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        for ($round = 0; $round < 12; $round++) {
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
        $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'), 'every index task is done');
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

    protected function getDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }
}

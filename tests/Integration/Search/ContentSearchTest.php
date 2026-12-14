<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoint;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use Symfony\Component\Process\ExecutableFinder;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\CloudDrive\DriveIndexFillMissingVectors;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * S1 on a real search service (Qdrant, `DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`) with the fake embedder: a sentence
 * inside a Markdown file and on page 2 of a PDF is found with its passage and page; a trashed file is gone from the
 * index; another tenant never sees a point; without the search service, the task table or the switch, the search
 * answers by name (inContent unsupported) and uploads work as before. Erasing a space, purging a file and dropping the
 * tenant's index leave no point and no stored text; a search in one space stays below the folder it names.
 */
class ContentSearchTest extends ServerApiTestCase
{
    public const string QDRANT_URL_TEST_ENV_NAME = 'DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL';

    protected string $collectionPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $qdrantUrl = (string)getenv(self::QDRANT_URL_TEST_ENV_NAME);
        if ($qdrantUrl === '' || @file_get_contents(rtrim($qdrantUrl, '/') . '/collections') === false) {
            $this->markTestSkipped('Needs a Qdrant (' . self::QDRANT_URL_TEST_ENV_NAME . ').');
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
                static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(self::QDRANT_URL_TEST_ENV_NAME));
                $this->getContentIndexService()->dropTenant();
            }
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
            static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, null);
            parent::tearDown();
        }
    }

    public function testASentenceInsideAFileIsFoundWithItsPassageAndPage(): void
    {
        $space = $this->createSpace('content', ['content']);
        $claims = static::writerClaims('account:1', ['content']);
        $this->uploadFile((int)$space['id'], 'notes.md', "# Building\n\nThe heat pump in the basement needs maintenance every spring.\n\nOther things follow here.", $claims, [], 'notes');
        $this->uploadFile((int)$space['id'], 'budget.txt', 'Office budget: chairs, desks and lamps for the new team.', $claims, [], 'budget');
        $this->uploadFile((int)$space['id'], 'ledger.pdf', static::buildTwoPagePdf('Cover page of the ledger', 'Invoice reconciliation happens monthly'), $claims, [], 'ledger');
        $this->runIndexJobs();

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('heat pump maintenance'), null, $claims));
        $this->assertTrue($answer['isContentSearchAvailable'] ?? null, json_encode($answer));
        $this->assertTrue($answer['isMeaningSearchAvailable'] ?? null);
        $this->assertNotContains('inContent', $answer['unsupportedFilters']);
        $items = static::elements($answer['items']);
        $this->assertSame('notes.md', $items[0]['name'] ?? null, json_encode($items));
        $this->assertStringContainsString('heat pump in the basement', (string)$items[0]['passage']);
        $this->assertSame('WORDS', $items[0]['matchedBy']);

        $pdfAnswer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('invoice reconciliation'), null, $claims));
        $pdfItems = static::elements($pdfAnswer['items']);
        $this->assertSame('ledger.pdf', $pdfItems[0]['name'] ?? null, json_encode($pdfItems));
        $this->assertSame(2, $pdfItems[0]['page']);
        $this->assertStringContainsString('Invoice reconciliation', (string)$pdfItems[0]['passage']);

        $inSpace = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=' . rawurlencode('heat pump'), null, $claims));
        $this->assertTrue($inSpace['isContentSearchAvailable'] ?? null);
        $this->assertSame('notes.md', static::elements($inSpace['items'])[0]['name'] ?? null);

        $byName = static::json($this->callApi('GET', '/api/drive/search?query=' . rawurlencode('heat pump'), null, $claims));
        $this->assertSame([], static::elements($byName['items']), 'without inContent only names are searched');
    }

    public function testTheContentSearchAppliesTheCreationWindowTheCreatorAndTheOriginOnBothRoutes(): void
    {
        $space = $this->createSpace('content-filters', ['content-filters']);
        $firstClaims = static::writerClaims('account:1', ['content-filters']);
        $secondClaims = static::writerClaims('account:2', ['content-filters']);
        $olderNodeId = (int)$this->uploadFile((int)$space['id'], 'first.md', 'The greenhouse irrigation valve leaks every morning.', $firstClaims, [], 'cfirst')['driveNode']['id'];
        $this->uploadFile((int)$space['id'], 'second.md', 'Greenhouse irrigation valve replaced by the agent today.', $secondClaims, ['fileWrite' => ['origin' => 'AGENT']], 'csecond');
        $this->runIndexJobs();
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "created" = NOW() - INTERVAL \'40 days\' WHERE "id" = ?', [$olderNodeId]);
        $tenDaysAgo = gmdate('Y-m-d', time() - 10 * 86400);
        $namesOf = function (string $path) use ($secondClaims): array {
            $answer = static::json($this->callApi('GET', $path, null, $secondClaims));
            $this->assertNotContains('inContent', $answer['unsupportedFilters'], json_encode($answer));
            foreach (['createdFrom', 'createdTo', 'uploadedBy', 'createdByMe', 'origin'] as $filterName) {
                $this->assertContains($filterName, $answer['supportedSearchFilters']);
            }
            $names = array_map(static fn (array $item): string => (string)$item['name'], static::elements($answer['items']));
            sort($names);
            return $names;
        };
        $query = 'inContent=true&query=' . rawurlencode('greenhouse irrigation valve');
        foreach (['/api/drive/spaces/' . $space['id'] . '/search?' . $query, '/api/drive/search?spaceIds=' . $space['id'] . '&' . $query] as $route) {
            $this->assertSame(['first.md', 'second.md'], $namesOf($route), $route);
            $this->assertSame(['second.md'], $namesOf($route . '&createdFrom=' . $tenDaysAgo), $route);
            $this->assertSame(['first.md'], $namesOf($route . '&createdTo=' . $tenDaysAgo), $route);
            $this->assertSame(['first.md'], $namesOf($route . '&uploadedBy=account:1'), $route);
            $this->assertSame(['second.md'], $namesOf($route . '&createdByMe=true'), $route);
            $this->assertSame(['second.md'], $namesOf($route . '&origin=AGENT'), $route);
            $this->assertSame([], $namesOf($route . '&origin=AGENT&uploadedBy=account:1'), $route);
        }
    }

    public function testATrashedFileLeavesTheIndex(): void
    {
        $space = $this->createSpace('trashing', ['trashing']);
        $claims = static::writerClaims('account:1', ['trashing']);
        $uploaded = $this->uploadFile((int)$space['id'], 'plan.md', 'The solar panels on the roof were cleaned in May.', $claims, [], 'plan');
        $this->runIndexJobs();
        $driveContentIndex = $this->getContentIndexService()->createContentIndex();
        $this->assertGreaterThan(0, $driveContentIndex->countPointsOfNode((int)$uploaded['driveNode']['id']));
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $uploaded['driveNode']['id'] . '/trash', null, $claims, 'trash-plan')->getStatusCode());
        $this->runIndexJobs();
        $this->assertSame(0, $driveContentIndex->countPointsOfNode((int)$uploaded['driveNode']['id']));
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('solar panels'), null, $claims));
        $this->assertSame([], static::elements($answer['items']));
    }

    public function testAnotherTenantNeverSeesAPoint(): void
    {
        $space = $this->createSpace('tenants', ['tenants']);
        $claims = static::writerClaims('account:1', ['tenants']);
        $uploaded = $this->uploadFile((int)$space['id'], 'secret.md', 'The vault code word is marmalade.', $claims, [], 'secret');
        $this->runIndexJobs();
        $settings = DriveContentIndexSettings::fromConfig();
        $qdrantUrl = (string)DriveContentIndexSettings::findQdrantUrl();
        $ownTenantId = $this->getContentIndexService()->createContentIndex()->getTenantId();
        $collectionName = $settings->buildCollectionName($ownTenantId);
        // another tenant pointed at the same collection (a misconfiguration): same space and node ids
        $otherTenantIndex = new DriveQdrantContentIndex($qdrantUrl, null, $collectionName, 'other-tenant');
        $driveIndexQuery = new DriveIndexQuery();
        $driveIndexQuery->tenantId = 'other-tenant';
        $driveIndexQuery->driveSpaceIds = [(int)$space['id']];
        $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encode('vault code word marmalade');
        $driveIndexQuery->denseVector = (new DriveFakeTextEmbedder(64))->embedTexts(['vault code word marmalade'], 5)[0];
        $this->assertSame(0, $otherTenantIndex->query($driveIndexQuery)->count(), 'the tenant filter is enforced by the adapter');
        $this->assertSame(0, $otherTenantIndex->countPointsOfNode((int)$uploaded['driveNode']['id']));
        $otherTenantIndex->deletePointsOfNode((int)$uploaded['driveNode']['id']);
        $this->assertGreaterThan(0, $this->getContentIndexService()->createContentIndex()->countPointsOfNode((int)$uploaded['driveNode']['id']), 'another tenant\'s delete never reaches our points');

        // a point of another tenant with our ids is never shown to us
        $foreignPoint = new DriveIndexPoint();
        $foreignPoint->pointId = DriveIndexPoint::buildPointId('other-tenant', 999999, DriveIndexPointPayload::KIND_CONTENT, 0);
        $foreignPoint->payload->tenantId = 'other-tenant';
        $foreignPoint->payload->driveSpaceId = (int)$space['id'];
        $foreignPoint->payload->driveNodeId = 999999;
        $foreignPoint->payload->kind = DriveIndexPointPayload::KIND_CONTENT;
        $foreignPoint->sparseVector = DriveSparseTextEncoder::encode('ginger biscuits recipe');
        $foreignPoint->denseVector = (new DriveFakeTextEmbedder(64))->embedTexts(['ginger biscuits recipe'], 5)[0];
        $foreignPoints = new DriveIndexPoints();
        $foreignPoints->add($foreignPoint);
        $otherTenantIndex->upsertPoints($foreignPoints);
        $ownQuery = clone $driveIndexQuery;
        $ownQuery->tenantId = $ownTenantId;
        $ownQuery->sparseVector = DriveSparseTextEncoder::encode('ginger biscuits recipe');
        $ownQuery->denseVector = (new DriveFakeTextEmbedder(64))->embedTexts(['ginger biscuits recipe'], 5)[0];
        foreach ($this->getContentIndexService()->createContentIndex()->query($ownQuery)->getElements() as $driveIndexHit) {
            $this->assertSame($ownTenantId, $driveIndexHit->payload->tenantId);
            $this->assertNotSame(999999, $driveIndexHit->payload->driveNodeId);
        }
    }

    public function testWithoutTheSearchServiceTheSearchAnswersByName(): void
    {
        $space = $this->createSpace('down', ['down']);
        $claims = static::writerClaims('account:1', ['down']);
        $this->uploadFile((int)$space['id'], 'heat-notes.md', 'The heat pump needs maintenance.', $claims, [], 'down');
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, 'http://127.0.0.1:9');
        $response = $this->callApi('GET', '/api/drive/search?inContent=true&query=heat', null, $claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $answer = static::json($response);
        $this->assertContains('inContent', $answer['unsupportedFilters']);
        $this->assertFalse($answer['isContentSearchAvailable'] ?? false);
        $this->assertSame(['heat-notes.md'], array_column(static::elements($answer['items']), 'name'), 'the names still answer');
        $inSpace = $this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=heat', null, $claims);
        $this->assertSame(200, $inSpace->getStatusCode(), (string)$inSpace->getContent());
        $this->assertContains('inContent', static::json($inSpace)['unsupportedFilters']);
        // an upload while the search service is down still works (its task waits)
        $this->uploadFile((int)$space['id'], 'later.md', 'Written while the index was down.', $claims, [], 'down-later');
    }

    public function testWithoutTheTaskTableOrTheSwitchEverythingWorksAsBefore(): void
    {
        $space = $this->createSpace('schema', ['schema']);
        $claims = static::writerClaims('account:1', ['schema']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveIndexTaskModel::getTableName();
        $connection->executeStatement('ALTER TABLE "' . $tableName . '" RENAME TO "' . $tableName . 'Away"');
        try {
            $uploaded = $this->uploadFile((int)$space['id'], 'early.md', 'Uploaded before the schema step.', $claims, [], 'early');
            $this->assertArrayHasKey('driveNode', $uploaded);
            $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=early', null, $claims));
            $this->assertSame(['early.md'], array_column(static::elements($answer['items']), 'name'));
        } finally {
            $connection->executeStatement('ALTER TABLE "' . $tableName . 'Away" RENAME TO "' . $tableName . '"');
        }
        $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'));

        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', false);
        $this->uploadFile((int)$space['id'], 'off.md', 'Uploaded with the index switched off.', $claims, [], 'off');
        $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'), 'no task while the index is off');
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=off', null, $claims));
        $this->assertContains('inContent', $answer['unsupportedFilters']);
        $this->assertSame(['off.md'], array_column(static::elements($answer['items']), 'name'));
    }

    public function testErasingASpaceLeavesNoPointAndNoStoredText(): void
    {
        $space = $this->createSpace('erasing', ['erasing']);
        $claims = static::writerClaims('account:1', ['erasing']);
        $uploaded = $this->uploadFile((int)$space['id'], 'diary.md', 'The orchard behind the barn was planted with pear trees.', $claims, [], 'diary');
        $this->runIndexJobs();
        $driveNodeId = (int)$uploaded['driveNode']['id'];
        $storageKey = static::findStorageKeyOfNode($driveNodeId);
        $objectStorage = $this->getBlobsService()->getObjectStorage();
        $driveContentIndex = $this->getContentIndexService()->createContentIndex();
        $this->assertGreaterThan(0, $driveContentIndex->countPointsOfNode($driveNodeId));
        $this->assertNotSame([], static::findIndexObjectKeys($storageKey), 'the text and vectors are stored next to the blob');

        $erase = $this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/erase', null, static::systemClaims(), 'erase-index');
        $this->assertSame(200, $erase->getStatusCode(), (string)$erase->getContent());
        $this->runIndexJobs();

        $this->assertSame(0, $driveContentIndex->countPointsOfNode($driveNodeId), 'no point of the erased space remains');
        $this->assertSame([], static::findIndexObjectKeys($storageKey), 'no stored text or vectors remain');
        $this->assertFalse($objectStorage->objectExists($storageKey));
        $driveIndexQuery = new DriveIndexQuery();
        $driveIndexQuery->tenantId = $driveContentIndex->getTenantId();
        $driveIndexQuery->driveSpaceIds = [(int)$space['id']];
        $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encode('orchard pear trees');
        $driveIndexQuery->denseVector = (new DriveFakeTextEmbedder(64))->embedTexts(['orchard pear trees'], 5)[0];
        $this->assertSame(0, $driveContentIndex->query($driveIndexQuery)->count(), 'no hit of the erased space');
    }

    public function testPurgingAFileLeavesNoPointAndNoStoredText(): void
    {
        $space = $this->createSpace('purging', ['purging']);
        $claims = static::writerClaims('account:1', ['purging']);
        $uploaded = $this->uploadFile((int)$space['id'], 'minutes.md', 'The committee approved the new bicycle racks.', $claims, [], 'minutes');
        $this->runIndexJobs();
        $driveNodeId = (int)$uploaded['driveNode']['id'];
        $storageKey = static::findStorageKeyOfNode($driveNodeId);
        $this->assertNotSame([], static::findIndexObjectKeys($storageKey));

        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $driveNodeId . '/trash', null, $claims, 'trash-minutes')->getStatusCode());
        $purged = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/purge', ['driveNodeIds' => [$driveNodeId]], $claims, 'purge-minutes'));
        $this->assertSame(1, $purged['result']['processedCount'], json_encode($purged));
        $this->runIndexJobs();

        $this->assertSame(0, $this->getContentIndexService()->createContentIndex()->countPointsOfNode($driveNodeId));
        $this->assertSame([], static::findIndexObjectKeys($storageKey), 'the purge deletes the stored text and vectors with the blob');
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('bicycle racks'), null, $claims));
        $this->assertSame([], static::elements($answer['items']));
    }

    public function testDroppingTheTenantsIndexDropsTheCollectionAndTheStoredText(): void
    {
        $space = $this->createSpace('dropping', ['dropping']);
        $claims = static::writerClaims('account:1', ['dropping']);
        $uploaded = $this->uploadFile((int)$space['id'], 'recipe.md', 'Knead the dough for ten minutes, then let it rest.', $claims, [], 'recipe');
        $this->runIndexJobs();
        $storageKey = static::findStorageKeyOfNode((int)$uploaded['driveNode']['id']);
        $this->assertNotSame([], static::findIndexObjectKeys($storageKey));
        $driveContentIndex = $this->getContentIndexService()->createContentIndex();
        $this->assertTrue($driveContentIndex->isAvailable());

        $this->getContentIndexService()->dropTenant();

        $this->assertFalse($driveContentIndex->isAvailable(), 'the collection is gone');
        $collectionUrl = rtrim((string)getenv(self::QDRANT_URL_TEST_ENV_NAME), '/') . '/collections/' . rawurlencode(DriveContentIndexSettings::fromConfig()->buildCollectionName($driveContentIndex->getTenantId()));
        $this->assertFalse(@file_get_contents($collectionUrl), 'Qdrant answers 404 for the collection');
        $this->assertSame([], static::findIndexObjectKeys($storageKey), 'no stored text or vectors remain');
        $this->assertTrue($this->getBlobsService()->getObjectStorage()->objectExists($storageKey), 'the file itself stays');
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('knead dough'), null, $claims));
        $this->assertContains('inContent', $answer['unsupportedFilters'], 'the search says the content is not searchable, never a 500');
    }

    public function testAContentSearchInOneSpaceStaysBelowTheFolderItNames(): void
    {
        $space = $this->createSpace('folders', ['folders']);
        $claims = static::writerClaims('account:1', ['folders']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Garden'], $claims, 'folder-garden'));
        $folderId = (int)($folder['driveNode']['id'] ?? 0);
        $this->assertGreaterThan(0, $folderId, json_encode($folder));
        $this->uploadFile((int)$space['id'], 'tomatoes.md', 'Tomatoes need water every evening in July.', $claims, ['folderNodeId' => $folderId], 'tomatoes');
        $this->uploadFile((int)$space['id'], 'cucumbers.md', 'Cucumbers need water every morning in July.', $claims, [], 'cucumbers');
        $this->runIndexJobs();

        $inFolder = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&inFolderId=' . $folderId . '&query=' . rawurlencode('water in July'), null, $claims));
        $this->assertTrue($inFolder['isContentSearchAvailable'] ?? null, json_encode($inFolder));
        $this->assertSame(['tomatoes.md'], array_column(static::elements($inFolder['items']), 'name'));
        $this->assertSame(['tomatoes.md'], array_column(static::elements($inFolder['driveNodes']), 'name'), 'the nodes come beside the items');
        $wholeSpace = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=' . rawurlencode('water in July'), null, $claims));
        $names = array_column(static::elements($wholeSpace['items']), 'name');
        sort($names);
        $this->assertSame(['cucumbers.md', 'tomatoes.md'], $names);
    }

    public function testAPictureKnownOnlyByItsDescriptionIsFoundAcrossLanguagesBelowTheOpenFolder(): void
    {
        // the fake embedder puts "auge" where "eye" is (as a multilingual model does); no prefix words in the vector
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        // the fake embedder's scale (0.34 for this pair), not the shipped model's: the minimum before 3.15.5
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.meaningMinScore', 0.32);
        $space = $this->createSpace('pictures', ['pictures']);
        $claims = static::writerClaims('account:1', ['pictures']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Bilder'], $claims, 'folder-bilder'));
        $folderId = (int)($folder['driveNode']['id'] ?? 0);
        $subfolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Makro', 'parentNodeId' => $folderId], $claims, 'folder-makro'));
        $subfolderId = (int)($subfolder['driveNode']['id'] ?? 0);
        $this->assertGreaterThan(0, $subfolderId, json_encode($subfolder));
        $insidePicture = $this->uploadFile((int)$space['id'], 'img-0001.png', DrivePictureFixtures::buildPng(8, 8), $claims, ['folderNodeId' => $subfolderId], 'inside');
        // the same depth elsewhere (the same number of path words: the same similarity)
        $otherFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Andere'], $claims, 'folder-andere'));
        $otherSubfolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Fotos', 'parentNodeId' => (int)$otherFolder['driveNode']['id']], $claims, 'folder-fotos'));
        $outsidePicture = $this->uploadFile((int)$space['id'], 'img-0002.png', DrivePictureFixtures::buildPng(9, 9), $claims, ['folderNodeId' => (int)$otherSubfolder['driveNode']['id']], 'outside');
        foreach ([$insidePicture, $outsidePicture] as $picture) {
            // the description a picture gets from its analysis: English, no word of the query
            EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['an eye', (int)$picture['driveNode']['id']]);
            $this->getIndexTasksService()->writeTask((int)$space['id'], (int)$picture['driveNode']['id']);
        }
        $this->runIndexJobs();

        $driveIndexQuery = new DriveIndexQuery();
        $driveIndexQuery->tenantId = $this->getContentIndexService()->createContentIndex()->getTenantId();
        $driveIndexQuery->driveSpaceIds = [(int)$space['id']];
        $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encodeQuery('auge');
        $driveIndexQuery->limit = 10;
        $this->assertSame(0, $this->getContentIndexService()->createContentIndex()->query($driveIndexQuery)->count(), 'no word of the query in the pictures: the words part alone finds nothing');

        $answer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&inFolderId=' . $folderId . '&query=auge', null, $claims));
        $items = static::elements($answer['items']);
        $this->assertSame(['img-0001.png'], array_column($items, 'name'), 'the picture below the open folder (a subfolder) only: ' . json_encode($answer));
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_MEANING, $items[0]['matchedBy']);
        if (property_exists(DriveNodeListItem::class, 'rankClass')) {
            $this->assertSame(DriveContentSearchHit::RANK_CLASS_MEANING, $items[0]['rankClass']);
            $this->assertSame('an eye', $items[0]['passage'], 'its description is its match line');
            $this->assertSame('FOLDER', $answer['scope']['kind'] ?? null);
            $this->assertSame($folderId, $answer['scope']['folderNodeId'] ?? null);
            $this->assertTrue($answer['scope']['includesSubfolders'] ?? null);
            $this->assertTrue($answer['isQualityCutApplied'] ?? null);
        }
        $wholeSpace = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=auge', null, $claims));
        $this->assertContains('img-0002.png', array_column(static::elements($wholeSpace['items']), 'name'), 'the other picture in the whole space');
        if (property_exists(DriveSearchRequest::class, 'includeBelowCut')) {
            $withBelowCut = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&includeBelowCut=true&query=auge', null, $claims));
            $pictureNames = array_column(static::elements($withBelowCut['items']), 'name');
            sort($pictureNames);
            $this->assertSame(['img-0001.png', 'img-0002.png'], $pictureNames, 'both pictures in the whole space (one may lie below the cut)');
        }
        $nothing = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=quantenphysik', null, $claims));
        $this->assertSame([], static::elements($nothing['items']), 'a query nothing is near stays empty');
    }

    public function testHitsComeInRankClassesAndWeakOnesAreCutAndCounted(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        if (!property_exists(DriveNodeListItem::class, 'rankClass')) {
            $this->markTestSkipped('Needs a client that declares the rank fields.');
        }
        $space = $this->createSpace('ranks', ['ranks']);
        $claims = static::writerClaims('account:1', ['ranks']);
        $this->uploadFile((int)$space['id'], 'notes.md', 'Die Lernkarten liegen im Schrank.', $claims, [], 'notes');
        $this->uploadFile((int)$space['id'], 'Lernkarten-Biologie.md', 'Zellen und Gewebe.', $claims, [], 'biology');
        $this->uploadFile((int)$space['id'], 'aktion.md', 'Die Aktion im Frühling: gewinnen Sie Preise.', $claims, [], 'campaign');
        $this->uploadFile((int)$space['id'], 'wetter.md', 'Frühling kommt bald, sagt Wetterbericht.', $claims, [], 'weather');
        $this->runIndexJobs();

        $answer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=Lernkarten', null, $claims));
        $items = static::elements($answer['items']);
        $this->assertSame(['Lernkarten-Biologie.md', 'notes.md'], array_column($items, 'name'), json_encode($answer));
        $this->assertSame(['NAME_PREFIX', 'ALL_WORDS'], array_column($items, 'rankClass'));
        $this->assertSame([[0, 10]], static::findRanges($items[0]['nameHighlights']));
        $this->assertSame([[4, 10]], static::findRanges($items[1]['passageHighlights']), 'the word in the passage');
        $this->assertSame(1, $items[1]['line']);

        $question = 'Was gibt es bei der Aktion im Frühling zu gewinnen?';
        $cutAnswer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=' . rawurlencode($question), null, $claims));
        $this->assertSame(['aktion.md'], array_column(static::elements($cutAnswer['items']), 'name'), 'one word of three is cut: ' . json_encode($cutAnswer));
        $this->assertGreaterThanOrEqual(1, $cutAnswer['belowCutCount']);
        $withBelowCut = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&includeBelowCut=true&query=' . rawurlencode($question), null, $claims));
        $belowCutItems = static::elements($withBelowCut['items']);
        $this->assertSame('aktion.md', $belowCutItems[0]['name']);
        $this->assertFalse($belowCutItems[0]['isBelowCut']);
        $belowCutByName = array_column($belowCutItems, 'isBelowCut', 'name');
        $this->assertTrue($belowCutByName['wetter.md'] ?? null, 'the cut hits after the others, marked: ' . json_encode($belowCutByName));
        $this->assertCount($cutAnswer['belowCutCount'] + 1, $belowCutItems);

        $acrossSpaces = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=Lernkarten', null, $claims));
        $this->assertSame('ALL_SPACES', $acrossSpaces['scope']['kind'] ?? null);
    }

    public function testAnAnswerWithoutTheContentIndexSaysWhy(): void
    {
        $space = $this->createSpace('index-down', ['index-down']);
        $claims = static::writerClaims('account:1', ['index-down']);
        $this->uploadFile((int)$space['id'], 'harbour-notes.md', 'Notes about the harbour.', $claims, [], 'notes');
        $this->runIndexJobs();
        // the index stops answering: the names answer, and the answer says why there is no content (3.15.2)
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, 'http://127.0.0.1:9');
        try {
            $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=harbour', null, $claims));
        } finally {
            static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(self::QDRANT_URL_TEST_ENV_NAME));
        }
        $this->assertContains('harbour-notes.md', array_column(static::elements($answer['items']), 'name'), json_encode($answer));
        $this->assertTrue($answer['meaningSkipped'] ?? null, json_encode($answer));
        $this->assertSame(DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE, $answer['meaningSkippedReason'] ?? null);
        $this->assertContains(DriveSearchService::SKIPPED_STAGE_CONTENT, $answer['skippedStages'] ?? []);
    }

    public function testPointsWithoutMeaningVectorsAreCountedAndTheirFilesQueued(): void
    {
        // indexed while the tenant had no embedder: words only
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_NONE);
        $space = $this->createSpace('vectors', ['vectors']);
        $claims = static::writerClaims('account:1', ['vectors']);
        $this->uploadFile((int)$space['id'], 'pump.md', 'The heat pump in the basement.', $claims, [], 'pump');
        $this->runIndexJobs();
        $driveContentIndex = $this->getContentIndexService()->createContentIndex();
        $this->assertSame(1, $driveContentIndex->countPointsWithoutDenseVector(DriveIndexPointPayload::KIND_FACTS));
        $this->assertGreaterThan(0, $driveContentIndex->countPointsWithoutDenseVector(DriveIndexPointPayload::KIND_CONTENT));

        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_FAKE);
        $dryRunCommandTester = new CommandTester(new DriveIndexFillMissingVectors());
        $this->assertSame(Command::SUCCESS, $dryRunCommandTester->execute(['--dryRun' => true, '--format' => 'json']));
        $dryRun = json_decode($dryRunCommandTester->getDisplay(), true);
        $this->assertSame([1, 0], [$dryRun['factsPointsWithoutVector'], $dryRun['queuedFiles']], $dryRunCommandTester->getDisplay());
        $commandTester = new CommandTester(new DriveIndexFillMissingVectors());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--format' => 'json']));
        $this->assertSame(1, json_decode($commandTester->getDisplay(), true)['queuedFiles'], $commandTester->getDisplay());
        $this->runIndexJobs();
        $this->assertSame(0, $driveContentIndex->countPointsWithoutDenseVector(), 'every point has its vector now');
    }

    public function testAHitIsCheckedByItsOwnNodeAndAStaleOneIsNotShown(): void
    {
        $space = $this->createSpace('accept', ['accept']);
        $claims = static::writerClaims('account:1', ['accept']);
        foreach (['alpha', 'beta', 'gamma', 'delta'] as $name) {
            $this->uploadFile((int)$space['id'], $name . '.md', 'Minutes of the ' . $name . ' meeting about parking.', $claims, [], 'accept-' . $name);
        }
        $zebra = $this->uploadFile((int)$space['id'], 'zebra.md', 'The lighthouse keeper polished the brass lantern.', $claims, [], 'accept-zebra');
        $stale = $this->uploadFile((int)$space['id'], 'yak.md', 'The lighthouse keeper wound the old clock.', $claims, [], 'accept-yak');
        $this->runIndexJobs();
        // the index still holds yak.md, PostgreSQL already has it in the trash (a task not yet run)
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "trashedAt" = NOW() WHERE "id" = ?', [(int)$stale['driveNode']['id']]);

        $answer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=' . rawurlencode('lighthouse keeper lantern'), null, $claims));
        $names = array_column(static::elements($answer['items']), 'name');
        $this->assertSame('zebra.md', $names[0] ?? null, 'the hit is accepted by its own node: ' . json_encode($names));
        $this->assertNotContains('yak.md', $names, 'a hit PostgreSQL does not accept is never shown');
        $this->assertSame((int)$zebra['driveNode']['id'], (int)(static::elements($answer['driveNodes'])[0]['id'] ?? 0));
    }

    /**
     * A scanned PDF whose extraction failed (field case: a sandbox that could not start a second time in one working
     * directory) is taken by `--reason=EXTRACTION_FAILED`, not by NO_TEXT_LAYER, and read with OCR; once read it is
     * taken by neither. Needs tesseract and pdftoppm.
     */
    public function testAPdfWhoseExtractionFailedIsReadAgainByTheBackfillOfItsReason(): void
    {
        $executableFinder = new ExecutableFinder();
        if ($executableFinder->find('tesseract') === null || $executableFinder->find('pdftoppm') === null) {
            $this->markTestSkipped('Needs tesseract and pdftoppm.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.ocr.enabled', true);
        $space = $this->createSpace('failedscans', ['failedscans']);
        $claims = static::writerClaims('account:1', ['failedscans']);
        $upload = $this->uploadFile((int)$space['id'], 'scan.pdf', DrivePdfFixtures::buildScannedPdf(['Cover of the folder', 'The heat pump needs service']), $claims, [], 'scan');
        $this->runIndexJobs();
        $driveBlob = new DriveBlob();
        $driveBlob->storageKey = static::findStorageKeyOfNode((int)$upload['driveNode']['id']);
        // the stored state of the field's 45 PDFs
        $this->getBlobsService()->getObjectStorage()->putObject(
            DriveDocumentTextService::buildTextStorageKey((string)$driveBlob->storageKey),
            DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED)->toStoredJson(),
            'application/json'
        );
        $this->assertSame(0, $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10, true)->requestedBlobCount, 'the default reason does not take it');
        $this->assertSame(1, $this->getDocumentTextService()->backfillTexts('EXTRACTION_FAILED', ['PDF'], 10, true)->requestedBlobCount);
        $this->assertSame(1, $this->getDocumentTextService()->backfillTexts('extraction_failed', ['PDF'], 10)->requestedBlobCount);
        $this->runDeriveJobs();
        $this->runIndexJobs();

        $readText = $this->getDocumentTextService()->findTextOfBlob($driveBlob);
        $this->assertTrue($readText?->isReady(), (string)$readText?->toStoredJson());
        $this->assertSame([1, 2], $readText->ocrPageNumbers);
        $this->assertSame(0, $this->getDocumentTextService()->backfillTexts('EXTRACTION_FAILED', ['PDF'], 10, true)->requestedBlobCount, 'read: taken by neither reason');
        $this->assertSame(0, $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10, true)->requestedBlobCount);
        $this->expectException(BadRequestException::class);
        $this->getDocumentTextService()->backfillTexts('TOO_LARGE', ['PDF'], 10, true);
    }

    /**
     * A scanned PDF stored while OCR was off waits with NO_TEXT_LAYER; the backfill (dry run first) reads it by OCR, its
     * file is indexed again and found by a word of the scan, with page and OCR flag (when the client knows the flag).
     * Needs tesseract and pdftoppm.
     */
    public function testAScannedPdfStoredBeforeOcrIsReadByTheBackfillAndFoundWithItsOcrFlag(): void
    {
        $executableFinder = new ExecutableFinder();
        if ($executableFinder->find('tesseract') === null || $executableFinder->find('pdftoppm') === null) {
            $this->markTestSkipped('Needs tesseract and pdftoppm.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.ocr.enabled', false);
        $space = $this->createSpace('scans', ['scans']);
        $claims = static::writerClaims('account:1', ['scans']);
        $upload = $this->uploadFile((int)$space['id'], 'scan.pdf', DrivePdfFixtures::buildScannedPdf(['Cover of the folder', 'The heat pump needs service']), $claims, [], 'scan');
        $this->runIndexJobs();
        $driveBlob = new DriveBlob();
        $driveBlob->storageKey = static::findStorageKeyOfNode((int)$upload['driveNode']['id']);
        $storedText = $this->getDocumentTextService()->findTextOfBlob($driveBlob);
        $this->assertSame(DriveDocumentText::REASON_NO_TEXT_LAYER, $storedText?->reason, (string)$storedText?->toStoredJson());
        $this->assertTrue($storedText->isWaitingForOcr(), 'OCR was off: the text waits for the backfill');
        $this->assertSame([], static::elements(static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('heat pump'), null, $claims))['items']));

        $this->assertSame(0, $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10, true)->requestedBlobCount, 'OCR off: nothing to backfill');
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.ocr.enabled', true);
        $dryRun = $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10, true);
        $this->assertSame(1, $dryRun->requestedBlobCount);
        $this->assertSame(0, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_derive']), 'a dry run sends nothing');
        $this->assertSame(1, $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10)->requestedBlobCount);
        $this->runDeriveJobs();
        $this->runIndexJobs();

        $readText = $this->getDocumentTextService()->findTextOfBlob($driveBlob);
        $this->assertTrue($readText?->isReady(), json_encode($readText?->toStoredJson()));
        $this->assertSame([1, 2], $readText->ocrPageNumbers);
        $this->assertSame(0, $this->getDocumentTextService()->backfillTexts('NO_TEXT_LAYER', ['PDF'], 10, true)->requestedBlobCount, 'read once, never again');
        $items = static::elements(static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('heat pump service'), null, $claims))['items']);
        $this->assertSame('scan.pdf', $items[0]['name'] ?? null, json_encode($items));
        $this->assertSame(2, $items[0]['page']);
        if (property_exists(DriveNodeListItem::class, 'isReadByOcr')) {
            $this->assertTrue($items[0]['isReadByOcr']);
        }
    }

    /**
     * K19 lists a picture without description whose TILE is READY; K20 keeps the host's caption (cleaned: no
     * text-direction character), refuses a caption of another blob and while captions are off; the search then finds the
     * picture by a word of its caption with the caption as its match line, the matched caption part and the count of
     * unreadable files in the scope (when the client knows these fields).
     */
    public function testAPictureIsFoundByItsMachineCaption(): void
    {
        $space = $this->createSpace('captions', ['captions']);
        $claims = static::writerClaims('account:1', ['captions']);
        $upload = $this->uploadFile((int)$space['id'], 'IMG_0042.png', DrivePictureFixtures::buildPng(64, 48), $claims, [], 'caption');
        $this->uploadFile((int)$space['id'], 'scan-later.png', DrivePictureFixtures::buildPng(32, 32), $claims, [], 'caption-other');
        $this->runIndexJobs();
        $driveNodeId = (int)$upload['driveNode']['id'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
        $connection->executeStatement(
            'INSERT INTO "DriveBlobDerivatives" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "storageKey", "priority", "attempts", "created", "updated")
             VALUES (?, ?, ?, ?, ?, ?, 0, 0, NOW(), NOW())
             ON CONFLICT ("driveBlobId", "kind", "variant") DO UPDATE SET "state" = EXCLUDED."state", "storageKey" = EXCLUDED."storageKey"',
            [(int)$space['id'], $driveBlobId, 'TILE', 'webp', 'READY', 'test-tile-key']
        );

        $candidatesResponse = $this->callApi('GET', '/api/drive/system/captions/candidates?limit=10', null, static::systemClaims());
        $candidates = static::json($candidatesResponse);
        $this->assertTrue($candidates['captionsEnabled'], json_encode($candidates));
        $candidateItems = static::elements($candidates['candidates']);
        $this->assertSame([$driveNodeId], array_column($candidateItems, 'driveNodeId'), 'only the picture with a READY tile');
        $this->assertSame($driveBlobId, $candidateItems[0]['driveBlobId']);

        $changed = $this->callApi('PUT', '/api/drive/system/nodes/' . $driveNodeId . '/caption', ['driveBlobId' => $driveBlobId + 1000, 'text' => 'x'], static::systemClaims());
        $this->assertSame(409, $changed->getStatusCode());
        $this->assertStringContainsString('CAPTION_BLOB_CHANGED', (string)$changed->getContent());
        $kept = static::json($this->callApi('PUT', '/api/drive/system/nodes/' . $driveNodeId . '/caption', [
            'driveBlobId' => $driveBlobId,
            'text' => "A red bicycle leans against a garden fence.\u{202E} Sunflowers grow behind it.",
            'keywords' => ['bicycle', 'fence', 'Bicycle', 'sunflower'],
            'visibleText' => null,
            'languageCode' => 'en',
            'model' => 'TEST.VISION_MODEL',
            'inputKind' => 'tile',
        ], static::systemClaims()));
        $this->assertSame('A red bicycle leans against a garden fence. Sunflowers grow behind it.', $kept['caption']['text']);
        $this->assertSame(['bicycle', 'fence', 'sunflower'], $kept['caption']['keywords']);
        $this->assertSame('TILE', $kept['caption']['inputKind']);
        $this->assertSame([], static::elements(static::json($this->callApi('GET', '/api/drive/system/captions/candidates', null, static::systemClaims()))['candidates']), 'captioned: no longer a candidate');
        $this->runIndexJobs();

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('bicycle fence'), null, $claims));
        $items = static::elements($answer['items']);
        $this->assertSame('IMG_0042.png', $items[0]['name'] ?? null, json_encode($items));
        $this->assertSame('DESCRIPTION', $items[0]['matchedPart']);
        $this->assertStringContainsString('red bicycle', (string)$items[0]['passage']);
        if (property_exists(DriveNodeListItem::class, 'meaningMatchText')) {
            $this->assertSame('A red bicycle leans against a garden fence.', $items[0]['meaningMatchText']);
        }
        if (property_exists(DriveSearchResult::class, 'unreadableFileCount')) {
            $this->assertSame(1, $answer['unreadableFileCount'], 'the other picture has neither description nor caption');
        }

        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.captions.enabled', false);
        $off = static::json($this->callApi('GET', '/api/drive/system/captions/candidates', null, static::systemClaims()));
        $this->assertFalse($off['captionsEnabled']);
        $this->assertStringContainsString('contentIndex.captions.enabled', (string)$off['captionsOffReason']);
        $refused = $this->callApi('PUT', '/api/drive/system/nodes/' . $driveNodeId . '/caption', ['driveBlobId' => $driveBlobId, 'text' => 'y'], static::systemClaims());
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertStringContainsString('CAPTIONS_OFF', (string)$refused->getContent());
    }

    /** @return string[] the content index's objects next to a blob */
    protected static function findIndexObjectKeys(string $storageKey): array
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService->getObjectStorage()->listObjects($storageKey . DriveContentIndexService::INDEX_OBJECT_INFIX)->getKeys();
    }

    protected static function findStorageKeyOfNode(int $driveNodeId): string
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
        return (string)$connection->fetchOne('SELECT "storageKey" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
    }

    public function testReleaseTwoAnswersPlacesFacetsFiltersSpellingAndFurtherMatches(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'placeCounts')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        $space = $this->createSpace('release2', ['release2']);
        $claims = static::writerClaims('account:1', ['release2']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Garden'], $claims, 'folder-garden'));
        $folderId = (int)$folder['driveNode']['id'];
        $this->uploadFile((int)$space['id'], 'tomatoes.md', 'Tomatoes need water every evening in July.', $claims, ['folderNodeId' => $folderId], 'tomatoes');
        $this->uploadFile((int)$space['id'], 'cucumbers.md', 'Cucumbers need water every morning in July.', $claims, [], 'cucumbers');
        $this->uploadFile((int)$space['id'], 'irrigation.pdf', static::buildTwoPagePdf('The water pump of the garden', 'Water the beds before noon'), $claims, [], 'irrigation');
        $this->runIndexJobs();
        // changed at 00:10 today in Berlin: the day before in UTC (the stored zone) at every hour of the run; the
        // periods are whole days of the caller's zone (3.15.3; before, the file was not "today" from 23:00 UTC on)
        $berlinMidnight = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')))->modify('+10 minutes')->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "created" = ?, "updated" = ? WHERE "name" = ? AND "driveSpaceId" = ?', [$berlinMidnight, $berlinMidnight, 'tomatoes.md', (int)$space['id']]);
        $base = '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&recognizeFilters=true&timeZone=Europe%2FBerlin';

        // place counts and facets beside the folder's hits; the hit's folders
        $inFolder = static::json($this->callApi('GET', $base . '&placeCounts=true&facets=true&inFolderId=' . $folderId . '&query=water', null, $claims));
        $this->assertSame(['tomatoes.md'], array_column(static::elements($inFolder['items']), 'name'), json_encode($inFolder));
        $this->assertSame(['Garden'], static::elements($inFolder['items'])[0]['folderNames']);
        $countsByKind = array_column(static::elements($inFolder['placeCounts']), 'count', 'kind');
        $this->assertSame(['FOLDER' => 1, 'SPACE' => 3, 'ALL_SPACES' => 3], $countsByKind);
        $periodsByValue = array_column(static::elements($inFolder['facets']['recentPeriods']), 'count', 'value');
        $this->assertSame(1, $periodsByValue['TODAY'] ?? null, json_encode($inFolder['facets']));
        $this->assertNotSame([], static::elements($inFolder['facets']['families']));

        // a type word becomes the type filter; declined, it searches as a word again
        $typed = static::json($this->callApi('GET', $base . '&query=' . rawurlencode('water pdf'), null, $claims));
        $this->assertSame(['irrigation.pdf'], array_column(static::elements($typed['items']), 'name'), json_encode($typed));
        $this->assertSame([['kinds', 'PDF']], array_map(static fn (array $filter): array => [$filter['filterName'], $filter['value']], static::elements($typed['recognizedFilters'])));
        $declined = static::json($this->callApi('GET', $base . '&declinedRecognizedFilters=' . rawurlencode('kinds:PDF') . '&query=' . rawurlencode('water pdf'), null, $claims));
        $this->assertNull($declined['recognizedFilters'] ?? null);
        // a pattern alone lists the type, newest first
        $pattern = static::json($this->callApi('GET', $base . '&query=' . rawurlencode('*.pdf'), null, $claims));
        $this->assertSame(['irrigation.pdf'], array_column(static::elements($pattern['items']), 'name'), json_encode($pattern));

        // both pages hold the word: the second is a further match of the same file
        $pages = static::elements(static::json($this->callApi('GET', $base . '&query=' . rawurlencode('water pdf'), null, $claims))['items']);
        $further = static::elements($pages[0]['furtherMatches'] ?? null);
        $this->assertCount(1, $further, json_encode($pages[0]));
        $this->assertNotSame($pages[0]['page'], $further[0]['page']);

        // a typo: suggested, or searched corrected
        $typo = static::json($this->callApi('GET', $base . '&query=tomatos', null, $claims));
        $this->assertSame('tomatoes', $typo['didYouMean'] ?? null, json_encode($typo));
        $corrected = static::json($this->callApi('GET', $base . '&autoCorrect=true&query=tomatos', null, $claims));
        $this->assertSame('tomatoes', $corrected['correctedQuery'] ?? null);
        $this->assertTrue($corrected['originalQueryHadNoHits']);
        $this->assertSame('tomatoes.md', static::elements($corrected['items'])[0]['name'] ?? null);
        $literal = static::json($this->callApi('GET', $base . '&autoCorrect=true&literalQuery=true&query=tomatos', null, $claims));
        $this->assertNull($literal['correctedQuery'] ?? null);

        // the same over every space (one ranked list)
        $across = static::json($this->callApi('GET', '/api/drive/search?inContent=true&recognizeFilters=true&placeCounts=true&query=water', null, $claims));
        $this->assertSame('ALL_SPACES', $across['scope']['kind']);
        $this->assertSame(3, array_column(static::elements($across['placeCounts']), 'count', 'kind')['ALL_SPACES'] ?? null, json_encode($across['placeCounts'] ?? null));
    }

    public function testASpaceCountCutFromTheRunOfEverySpaceEqualsTheSpacesOwnAndOnlyTheFirstHitsGetPassages(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'placeCounts')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        $space = $this->createSpace('countsa', ['countsa']);
        $otherSpace = $this->createSpace('countsb', ['countsb']);
        $claims = static::writerClaims('account:1', ['countsa', 'countsb']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Beds'], $claims, 'folder-beds'));
        $folderId = (int)$folder['driveNode']['id'];
        $this->uploadFile((int)$space['id'], 'roses.md', 'Roses need water at dawn.', $claims, ['folderNodeId' => $folderId], 'roses');
        $this->uploadFile((int)$space['id'], 'tulips.md', 'Tulips need water in spring.', $claims, [], 'tulips');
        $this->uploadFile((int)$space['id'], 'ferns.md', 'Ferns need water and shade.', $claims, [], 'ferns');
        $this->uploadFile((int)$otherSpace['id'], 'cacti.md', 'Cacti need little water.', $claims, [], 'cacti');
        $this->runIndexJobs();
        $base = '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=water';

        // the folder search counts its space from the run of every space (no run of its own): as the space search counts it
        $inFolder = static::json($this->callApi('GET', $base . '&placeCounts=true&inFolderId=' . $folderId, null, $claims));
        $countsByKind = array_column(static::elements($inFolder['placeCounts']), 'count', 'kind');
        $inSpace = static::json($this->callApi('GET', $base . '&placeCounts=true', null, $claims));
        $this->assertSame(['FOLDER' => 1, 'SPACE' => 3, 'ALL_SPACES' => 4], $countsByKind, json_encode($inFolder['placeCounts']));
        $this->assertSame($countsByKind['SPACE'], array_column(static::elements($inSpace['placeCounts']), 'count', 'kind')['SPACE'] ?? null);
        $this->assertSame(['FOLDER', 'SPACE', 'ALL_SPACES'], array_column(static::elements($inFolder['placeCounts']), 'kind'), 'the places in their order');

        // the passages of the first hits only (`search.passageHitsPerPage`)
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.passageHitsPerPage', 1);
        $items = static::elements(static::json($this->callApi('GET', $base, null, $claims))['items']);
        $this->assertCount(3, $items);
        $this->assertSame([true, false, false], array_map(static fn (array $item): bool => ($item['passage'] ?? null) !== null, $items), json_encode($items));
        // past the limit nothing is known of the text: no passage, page or line, and OCR not known (null, not false)
        foreach (array_slice($items, 1) as $item) {
            $this->assertSame([null, null, null], [$item['passage'] ?? null, $item['page'] ?? null, $item['line'] ?? null]);
            if (DriveSearchService::isPropertyNullable(new DriveNodeListItem(), 'isReadByOcr')) {
                $this->assertNull($item['isReadByOcr'] ?? null, json_encode($item));
            }
        }
        if (DriveSearchService::isPropertyNullable(new DriveNodeListItem(), 'isReadByOcr')) {
            $this->assertFalse($items[0]['isReadByOcr'], 'its text was read: no OCR');
        }
    }

    public function testTranslatedTermsDescriptionWordsAndUnreadablePictures(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'translatedTerms')) {
            $this->markTestSkipped('Needs a client that declares translatedTerms.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        $space = $this->createSpace('release2b', ['release2b']);
        $claims = static::writerClaims('account:1', ['release2b']);
        $eye = $this->uploadFile((int)$space['id'], 'body-eye-2.png', DrivePictureFixtures::buildPng(8, 8), $claims, [], 'eye');
        $ear = $this->uploadFile((int)$space['id'], 'body-ear.png', DrivePictureFixtures::buildPng(9, 9), $claims, [], 'ear');
        $knee = $this->uploadFile((int)$space['id'], 'body-knee.png', DrivePictureFixtures::buildPng(10, 10), $claims, [], 'knee');
        $this->uploadFile((int)$space['id'], 'hand.md', 'Wash your hand before dinner.', $claims, [], 'hand');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['A hand-drawn vocabulary card of a knee, soft colours, white background', (int)$knee['driveNode']['id']]);
        $connection->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['an ear', (int)$ear['driveNode']['id']]);
        foreach ([$ear, $knee] as $picture) {
            $this->getIndexTasksService()->writeTask((int)$space['id'], (int)$picture['driveNode']['id']);
        }
        $this->runIndexJobs();
        $base = '/api/drive/spaces/' . $space['id'] . '/search?inContent=true';

        // "auge" with the host's translation "eye": the eye picture, marked as found by the translation
        $translated = static::json($this->callApi('GET', $base . '&translatedTerms=' . rawurlencode('eye|eyes') . '&query=auge', null, $claims));
        $items = static::elements($translated['items']);
        $this->assertSame('body-eye-2.png', $items[0]['name'] ?? null, json_encode($translated));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, $items[0]['rankClass']);
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_TRANSLATION, $items[0]['matchedBy']);
        $this->assertSame('eye', $items[0]['translatedTerm']);

        // "hand": the file holding the word ranks; the picture whose prompt says "hand-drawn" lies below the cut
        $hand = static::json($this->callApi('GET', $base . '&includeBelowCut=true&query=hand', null, $claims));
        $belowCutByName = array_column(static::elements($hand['items']), 'isBelowCut', 'name');
        $this->assertFalse($belowCutByName['hand.md'] ?? null, json_encode($hand));
        $this->assertTrue($belowCutByName['body-knee.png'] ?? true, 'a compound in the description is no hit: ' . json_encode($belowCutByName));

        // the pictures nobody described: counted by kind and listed
        $counted = static::json($this->callApi('GET', $base . '&placeCounts=true&query=body', null, $claims));
        $this->assertSame(1, $counted['unreadableFiles']['pictureWithoutDescriptionCount'] ?? null, json_encode($counted['unreadableFiles'] ?? null));
        $listed = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?unreadable=PICTURE_WITHOUT_DESCRIPTION&query=', null, $claims));
        $this->assertSame(['body-eye-2.png'], array_column(static::elements($listed['items']), 'name'), json_encode($listed));
        $this->assertSame((int)$eye['driveNode']['id'], static::elements($listed['items'])[0]['id']);
    }

    public function testCaptionWordsAreFoundAndTranslationsMatchWholeWordsOnly(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'translatedTerms')) {
            $this->markTestSkipped('Needs a client that declares translatedTerms.');
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', '');
        $space = $this->createSpace('retest', ['retest']);
        $claims = static::writerClaims('account:1', ['retest']);
        $earPicture = $this->uploadFile((int)$space['id'], 'body-ear.png', DrivePictureFixtures::buildPng(11, 11), $claims, [], 'retest-ear');
        $bellyPicture = $this->uploadFile((int)$space['id'], 'body-belly.png', DrivePictureFixtures::buildPng(12, 12), $claims, [], 'retest-belly');
        $this->uploadFile((int)$space['id'], 'feel-fear.png', DrivePictureFixtures::buildPng(13, 13), $claims, [], 'retest-fear');
        $this->uploadFile((int)$space['id'], 'posture.md', 'Keep your back straight while sitting.', $claims, [], 'retest-back');
        $this->uploadFile((int)$space['id'], 'teeth.md', 'The last back tooth is the wisdom tooth.', $claims, [], 'retest-tooth');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // the generation prompts of the field: English, a German word inside a compound ("Rohrzange")
        $connection->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['A hand-drawn vocabulary card, a Rohrzange in the corner, soft colours', (int)$earPicture['driveNode']['id']]);
        $connection->executeStatement('UPDATE "DriveNodes" SET "description" = ? WHERE "id" = ?', ['A hand-drawn vocabulary card, soft colours, white background', (int)$bellyPicture['driveNode']['id']]);
        $captions = [
            [$earPicture, 'Eine Zeichnung: das Ohr eines Kindes.', ['Ohr', 'ear'], 'Ohr'],
            [$bellyPicture, 'Eine Zeichnung: der Bauch.', ['Bauch', 'belly'], null],
        ];
        $this->runIndexJobs();
        foreach ($captions as [$picture, $captionText, $keywords, $visibleText]) {
            $driveNodeId = (int)$picture['driveNode']['id'];
            $driveBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
            $connection->executeStatement(
                'INSERT INTO "DriveBlobDerivatives" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "storageKey", "priority", "attempts", "created", "updated")
                 VALUES (?, ?, ?, ?, ?, ?, 0, 0, NOW(), NOW())
                 ON CONFLICT ("driveBlobId", "kind", "variant") DO UPDATE SET "state" = EXCLUDED."state", "storageKey" = EXCLUDED."storageKey"',
                [(int)$space['id'], $driveBlobId, 'TILE', 'webp', 'READY', 'test-tile-key-' . $driveNodeId]
            );
            $kept = $this->callApi('PUT', '/api/drive/system/nodes/' . $driveNodeId . '/caption', [
                'driveBlobId' => $driveBlobId, 'text' => $captionText, 'keywords' => $keywords, 'visibleText' => $visibleText,
                'languageCode' => 'de', 'model' => 'TEST.VISION_MODEL', 'inputKind' => 'tile',
            ], static::systemClaims());
            $this->assertSame(200, $kept->getStatusCode(), (string)$kept->getContent());
        }
        $this->runIndexJobs();
        $base = '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&includeBelowCut=true';

        // the caption's words are words: above the cut, also beside a description that holds "ohr" inside a compound
        foreach (['ohr' => 'body-ear.png', 'bauch' => 'body-belly.png'] as $query => $expectedName) {
            $answer = static::json($this->callApi('GET', $base . '&query=' . $query, null, $claims));
            $itemsByName = array_column(static::elements($answer['items']), null, 'name');
            $this->assertArrayHasKey($expectedName, $itemsByName, $query . ': ' . json_encode($answer));
            $this->assertFalse($itemsByName[$expectedName]['isBelowCut'], $query . ': ' . json_encode($itemsByName[$expectedName]));
            $this->assertSame(DriveContentSearchHit::RANK_CLASS_ALL_WORDS, $itemsByName[$expectedName]['rankClass'], $query);
        }

        // "ohr" translated to "ear": the ear picture, never "feel-fear.png" ("ear" inside "fear")
        $translated = static::json($this->callApi('GET', $base . '&translatedTerms=ear&query=' . rawurlencode('oreille'), null, $claims));
        $names = array_column(static::elements($translated['items']), 'name');
        $this->assertContains('body-ear.png', $names, json_encode($translated));
        $translatedByName = array_column(static::elements($translated['items']), null, 'name');
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, $translatedByName['body-ear.png']['rankClass']);
        $this->assertNotSame(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, $translatedByName['feel-fear.png']['rankClass'] ?? null, json_encode($translatedByName['feel-fear.png'] ?? null));

        // "backenzahn" → "molar|back tooth": a term counts with all of its words, never by one word of it
        $molar = static::json($this->callApi('GET', $base . '&translatedTerms=' . rawurlencode('molar|back tooth') . '&query=backenzahn', null, $claims));
        $molarByName = array_column(static::elements($molar['items']), null, 'name');
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, $molarByName['teeth.md']['rankClass'] ?? null, json_encode($molar));
        $this->assertSame('back tooth', $molarByName['teeth.md']['translatedTerm']);
        $this->assertNotSame(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, $molarByName['posture.md']['rankClass'] ?? null, json_encode($molarByName['posture.md'] ?? null));
    }

    public function testReleaseTwoLatencyIsMeasured(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'placeCounts')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('latency', ['latency']);
        $claims = static::writerClaims('account:1', ['latency']);
        for ($fileNumber = 1; $fileNumber <= 40; ++$fileNumber) {
            $this->uploadFile((int)$space['id'], 'note-' . $fileNumber . '.md', 'Note ' . $fileNumber . ': the water pump in the garden needs a check every ' . ($fileNumber % 7 + 1) . ' weeks.', $claims, [], 'note' . $fileNumber);
        }
        $this->runIndexJobs();
        $base = '/api/drive/spaces/' . $space['id'] . '/search?inContent=true&query=' . rawurlencode('water pump');
        $variants = ['plain' => '', 'placeCounts+facets' => '&placeCounts=true&facets=true', 'all of release 2' => '&placeCounts=true&facets=true&recognizeFilters=true&autoCorrect=true&timeZone=Europe%2FBerlin'];
        $medianMillisecondsByVariant = [];
        foreach ($variants as $variantName => $parameters) {
            $this->callApi('GET', $base . $parameters, null, $claims);
            $durations = [];
            for ($run = 0; $run < 7; ++$run) {
                $startedAt = hrtime(true);
                $response = $this->callApi('GET', $base . $parameters, null, $claims);
                $durations[] = (hrtime(true) - $startedAt) / 1_000_000;
                $this->assertSame(200, $response->getStatusCode());
            }
            sort($durations);
            $medianMillisecondsByVariant[$variantName] = round($durations[3], 1);
        }
        fwrite(STDERR, "\n[search latency, 40 files, median of 7] " . json_encode($medianMillisecondsByVariant) . "\n");
        $this->assertLessThan(3 * max(50.0, $medianMillisecondsByVariant['plain']), $medianMillisecondsByVariant['all of release 2']);
    }

    public function testACorrectionNeverReplacesARealWordWhoseTranslationsHit(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'autoCorrect')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('zahn', ['zahn']);
        $claims = static::writerClaims('account:1', ['zahn']);
        $this->uploadFile((int)$space['id'], 'zahl.txt', 'Die Zahl der Teilnehmer steht fest.', $claims, [], 'zahl');
        $this->uploadFile((int)$space['id'], 'build.py', 'zahl = 42  # die Zahl', $claims, [], 'build');
        $this->uploadFile((int)$space['id'], 'eye-tooth.md', 'An eye tooth is a canine tooth of the upper jaw.', $claims, [], 'tooth');
        $this->uploadFile((int)$space['id'], 'gewinnspiel.md', 'Gewinnspiel im Sommer: alle Preise und Teilnahmebedingungen.', $claims, [], 'gewinn');
        $this->runIndexJobs();
        $base = '/api/drive/search?inContent=true&autoCorrect=true';

        // field case: "zahn" has no word hit of its own, its translation "tooth" hits: no correction to "zahl"
        // (the fake embedder's similarities are low: the threshold of a word understood is set to 0 here)
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.translationUnderstoodMinSimilarity', 0.0);
        $translated = static::json($this->callApi('GET', $base . '&query=zahn&translatedTerms=tooth', null, $claims));
        $this->assertNull($translated['correctedQuery'] ?? null, json_encode($translated));
        $this->assertContains('eye-tooth.md', array_column(static::elements($translated['items']), 'name'));
        // a translation hit as close by meaning as `translationUnderstoodMinSimilarity` asks: a word, not a typo; nothing offered (3.15.2)
        $toothSimilarity = array_column(static::elements($translated['items']), 'meaningSimilarity', 'name')['eye-tooth.md'] ?? null;
        $this->assertIsFloat($toothSimilarity, json_encode($translated['items']));
        $this->assertNull($translated['didYouMean'] ?? null, 'the translation hit is strong');
        // a translation hit weaker than the threshold: the correction is offered, not applied
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.translationUnderstoodMinSimilarity', min(1.0, $toothSimilarity + 0.01));
        $weaklyTranslated = static::json($this->callApi('GET', $base . '&query=zahn&translatedTerms=tooth', null, $claims));
        $this->assertNull($weaklyTranslated['correctedQuery'] ?? null);
        $this->assertSame('zahl', $weaklyTranslated['didYouMean'] ?? null, 'offered, not applied');
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.translationUnderstoodMinSimilarity', 0.0);

        // without translations (none, or none that hit), the correction is searched
        $untranslated = static::json($this->callApi('GET', $base . '&query=zahn', null, $claims));
        $this->assertSame('zahl', $untranslated['correctedQuery'] ?? null, json_encode($untranslated));
        $this->assertContains('zahl.txt', array_column(static::elements($untranslated['items']), 'name'));

        // some of the words hit ("gewinnspiel"): the query is never replaced
        $someWords = static::json($this->callApi('GET', $base . '&query=' . rawurlencode('gewinnspiel preise'), null, $claims));
        $this->assertNull($someWords['correctedQuery'] ?? null, json_encode($someWords));
        $this->assertContains('gewinnspiel.md', array_column(static::elements($someWords['items']), 'name'));
    }

    public function testATranslationThatIsTheQuerySpeltRightIsSearchedAsTheCorrection(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'autoCorrect')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('lernkarten', ['lernkarten']);
        $claims = static::writerClaims('account:1', ['lernkarten']);
        $this->uploadFile((int)$space['id'], 'Lernkarten-Biologie.md', 'Zellen, Gewebe und Organe.', $claims, [], 'karten');
        $this->uploadFile((int)$space['id'], 'vocabulary.md', 'Flashcards for the English lesson.', $claims, [], 'flash');
        $this->runIndexJobs();
        $base = '/api/drive/search?inContent=true&autoCorrect=true';

        // field case: the model "translated" the typo into its own spelling: that is the correction, searched by name
        $typo = static::json($this->callApi('GET', $base . '&query=lernkartne&translatedTerms=' . rawurlencode('lernkarten|flashcards'), null, $claims));
        $this->assertSame('lernkarten', $typo['correctedQuery'] ?? null, json_encode($typo));
        $names = array_column(static::elements($typo['items']), 'name');
        $this->assertSame('Lernkarten-Biologie.md', $names[0] ?? null, 'found by its name, first');
        $this->assertSame(1, $typo['belowCutCount'] ?? null, 'the real translation still searched (below the name hit, as beside every word hit)');

        // a real translation is no correction
        $real = static::json($this->callApi('GET', $base . '&query=lernkarten&translatedTerms=flashcards', null, $claims));
        $this->assertNull($real['correctedQuery'] ?? null);
    }

    public function testATypoFoundOnlyByItsTranslationIsCorrected(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'autoCorrect')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('lernkatren', ['lernkatren']);
        $claims = static::writerClaims('account:1', ['lernkatren']);
        $this->uploadFile((int)$space['id'], 'Lernkarten-Biologie.md', 'Zellen, Gewebe und Organe.', $claims, [], 'karten');
        $this->uploadFile((int)$space['id'], 'vocabulary.md', 'Flashcards for the English lesson.', $claims, [], 'flash');
        $this->runIndexJobs();
        $base = '/api/drive/search?inContent=true&autoCorrect=true';

        // field case: the model translated the typo to something else ("flashcards"), one TRANSLATED_WORDS hit
        foreach (['lernkatren', 'lernkarrten'] as $typo) {
            $answer = static::json($this->callApi('GET', $base . '&query=' . $typo . '&translatedTerms=flashcards', null, $claims));
            $this->assertSame('lernkarten', $answer['correctedQuery'] ?? null, $typo . ': ' . json_encode($answer));
            $names = array_column(static::elements($answer['items']), 'name');
            $this->assertSame('Lernkarten-Biologie.md', $names[0] ?? null, $typo);
        }
    }

    public function testALiteralHitOnlyInCodeOrMarkupRanksAfterATranslationInTheFacts(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'translatedTerms')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('zahnarzt', ['zahnarzt']);
        $claims = static::writerClaims('account:1', ['zahnarzt']);
        $this->uploadFile((int)$space['id'], 'source.html', '<html><body><p class="zahn">zahn</p></body></html>', $claims, [], 'html');
        $this->uploadFile((int)$space['id'], 'page.md', '# Seite' . "\n\n" . 'Ein Absatz über den zahn.', $claims, [], 'md');
        $this->uploadFile((int)$space['id'], 'molar-tooth.dat', 'binary', $claims, [], 'chart');
        $this->uploadFile((int)$space['id'], 'brief.txt', 'Der zahn tut seit Montag weh.', $claims, [], 'brief');
        $this->runIndexJobs();
        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=zahn&translatedTerms=tooth&includeBelowCut=true', null, $claims));
        $items = static::elements($answer['items']);
        $names = array_column($items, 'name');
        $this->assertSame('brief.txt', $names[0] ?? null, 'a literal hit in a normal document stays above translations');
        $this->assertSame('molar-tooth.dat', $names[1] ?? null, 'the translation in the name before code and markup');
        $this->assertEqualsCanonicalizing(['source.html', 'page.md'], array_slice($names, 2, 2));
    }

    public function testAWordRecognisedAsAFilterLeavesTheTranslationsToo(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'recognizeFilters')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        // field case "Auge Bild": "Bild" is the type PICTURE, the host's translation "eye image" must not search "image"
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'Auge Bild';
        $driveSearchRequest->recognizeFilters = true;
        $driveSearchRequest->translatedTerms = ['eye image', 'Bild'];
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        $recognizedFilters = $driveSearchService->applyQueryUnderstanding($driveSearchRequest);
        $this->assertNotNull($recognizedFilters);
        $this->assertSame('Auge', trim($driveSearchRequest->query));
        $this->assertSame(['eye'], $driveSearchRequest->translatedTerms, 'the type word leaves the translations; a term of only that word goes');
    }

    public function testFacetsOfATypeFilteredSearchCountFromTheSameCandidates(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'facets')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $space = $this->createSpace('facets', ['facets']);
        $claims = static::writerClaims('account:1', ['facets']);
        for ($fileNumber = 1; $fileNumber <= 60; ++$fileNumber) {
            $this->uploadFile((int)$space['id'], 'pump-' . $fileNumber . ($fileNumber % 3 === 0 ? '.html' : '.md'), 'Note ' . $fileNumber . ': the water pump in the garden needs a check every ' . ($fileNumber % 7 + 1) . ' weeks.', $claims, [], 'f' . $fileNumber);
        }
        $this->uploadFile((int)$space['id'], 'pump-manual.pdf', static::buildTwoPagePdf('The water pump manual', 'Check the pump every spring'), $claims, [], 'manual');
        $this->runIndexJobs();
        $berlinMidnight = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')))->modify('+10 minutes')->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "created" = ?, "updated" = ? WHERE "name" = ? AND "driveSpaceId" = ?', [$berlinMidnight, $berlinMidnight, 'pump-manual.pdf', (int)$space['id']]);
        $base = '/api/drive/search?inContent=true&facets=true&timeZone=Europe%2FBerlin&translatedTerms=' . rawurlencode('Wasserpumpe') . '&query=' . rawurlencode('water pump');
        $unfiltered = static::json($this->callApi('GET', $base, null, $claims));
        $filteredPath = $base . '&kinds=PDF';
        $this->callApi('GET', $filteredPath, null, $claims);
        $durations = [];
        $facetMilliseconds = [];
        $filtered = [];
        for ($run = 0; $run < 5; ++$run) {
            $startedAt = hrtime(true);
            $response = $this->callApi('GET', $filteredPath, null, $claims);
            $durations[] = (hrtime(true) - $startedAt) / 1_000_000;
            preg_match('/(?<![a-z-])facets;dur=(\d+)/', (string)$response->headers->get('Server-Timing'), $facetsMatch);
            $facetMilliseconds[] = (int)($facetsMatch[1] ?? -1);
            $filtered = static::json($response);
        }
        sort($durations);
        sort($facetMilliseconds);
        fwrite(STDERR, "\n[type-filtered search with facets, 61 files, median of 5] " . round($durations[2], 1) . ' ms, facets ' . $facetMilliseconds[2] . " ms\n");
        $this->assertSame(['pump-manual.pdf'], array_column(static::elements($filtered['items']), 'name'));
        // the facets ignore the type filter: the same counts as the unfiltered search's
        $this->assertEquals($unfiltered['facets']['families'], $filtered['facets']['families'], json_encode([$unfiltered['facets'], $filtered['facets']]));
        $periodsByValue = array_column(static::elements($filtered['facets']['recentPeriods']), 'count', 'value');
        $this->assertSame(1, $periodsByValue['TODAY'] ?? null, 'the periods count under the type filter');
    }

    public function testAFilterOnlySearchListsEveryMatchNewestChangeFirstInEveryScope(): void
    {
        if (!property_exists(DriveSearchResult::class, 'orderedBy')) {
            $this->markTestSkipped('Needs a client that declares orderedBy.');
        }
        $space = $this->createSpace('filteronly', ['filteronly']);
        $claims = static::writerClaims('account:1', ['filteronly']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $hoursAgoByName = ['old.md' => 72, 'newest.md' => 1, 'middle.md' => 24, 'picture.png' => 2];
        foreach ($hoursAgoByName as $name => $hoursAgo) {
            $upload = $this->uploadFile((int)$space['id'], $name, 'Notes about ' . $name, $claims, [], 'fo' . $hoursAgo);
            $connection->executeStatement('UPDATE "DriveNodes" SET "updated" = NOW() - (? || \' hours\')::interval WHERE "id" = ?', [(string)$hoursAgo, (int)$upload['driveNode']['id']]);
        }
        $this->runIndexJobs();
        $expected = ['newest.md', 'middle.md', 'old.md'];
        $paths = [
            'space' => '/api/drive/spaces/' . $space['id'] . '/search?kinds=TEXT',
            'all spaces' => '/api/drive/search?kinds=TEXT',
            'all spaces, content and translations asked' => '/api/drive/search?kinds=TEXT&inContent=true&autoCorrect=true&recognizeFilters=true&translatedTerms=notes',
        ];
        foreach ($paths as $scope => $path) {
            $answer = static::json($this->callApi('GET', $path, null, $claims));
            $this->assertSame($expected, array_column(static::elements($answer['items']), 'name'), $scope . ': ' . json_encode($answer));
            $this->assertSame('MODIFIED', $answer['orderedBy'] ?? null, $scope);
            $this->assertNull($answer['correctedQuery'] ?? null, $scope);
            $this->assertNull($answer['didYouMean'] ?? null, $scope);
        }
        $ranked = static::json($this->callApi('GET', '/api/drive/search?kinds=TEXT&query=notes', null, $claims));
        $this->assertNull($ranked['orderedBy'] ?? null, 'a search with words is ranked');
        // nothing matched without words: no match reason on the hits
        foreach (static::elements(static::json($this->callApi('GET', '/api/drive/search?kinds=TEXT&inContent=true', null, $claims))['items']) as $item) {
            $this->assertNull($item['matchedBy'] ?? null, json_encode($item));
            $this->assertNull($item['rankClass'] ?? null);
        }
        // the type filter by either name on every route
        if (property_exists(DriveSearchRequest::class, 'families')) {
            foreach ([
                'all spaces, families' => '/api/drive/search?spaceIds=' . $space['id'] . '&families=IMAGE',
                'all spaces, family' => '/api/drive/search?family=IMAGE',
                'all spaces, kinds' => '/api/drive/search?kinds=IMAGE',
                'space, families' => '/api/drive/spaces/' . $space['id'] . '/search?families=IMAGE',
                'space, kinds' => '/api/drive/spaces/' . $space['id'] . '/search?kinds=IMAGE',
            ] as $route => $path) {
                $response = $this->callApi('GET', $path, null, $claims);
                $this->assertSame(200, $response->getStatusCode(), $route . ': ' . $response->getContent());
                $this->assertSame(['picture.png'], array_column(static::elements(static::json($response)['items']), 'name'), $route);
            }
            $unknown = $this->callApi('GET', '/api/drive/search?families=SCAN', null, $claims);
            $this->assertSame(400, $unknown->getStatusCode());
            $this->assertStringContainsString('SCAN', (string)$unknown->getContent());
        }
    }

    public function testAllSpacesSearchAnswersItsStagesAndRunsOnce(): void
    {
        if (!property_exists(DriveSearchRequest::class, 'placeCounts')) {
            $this->markTestSkipped('Needs a client that declares the release 2 search fields.');
        }
        $scopeKeys = [];
        $spaceIds = [];
        for ($spaceNumber = 1; $spaceNumber <= 12; ++$spaceNumber) {
            $scopeKeys[] = 'allspaces' . $spaceNumber;
            $spaceIds[] = (int)$this->createSpace('allspaces-' . $spaceNumber, ['allspaces' . $spaceNumber])['id'];
        }
        $claims = static::writerClaims('account:1', $scopeKeys);
        foreach ($spaceIds as $spaceIndex => $spaceId) {
            for ($fileNumber = 1; $fileNumber <= 20; ++$fileNumber) {
                $this->uploadFile($spaceId, 'pump-' . $spaceIndex . '-' . $fileNumber . '.md', 'Note ' . $fileNumber . ' of area ' . $spaceIndex . ': the water pump in the garden needs a check every ' . ($fileNumber % 7 + 1) . ' weeks.', $claims, [], 'as' . $spaceIndex . 'f' . $fileNumber);
            }
        }
        $this->runIndexJobs();
        $path = '/api/drive/search?inContent=true&query=' . rawurlencode('water pump') . '&placeCounts=true&facets=true&recognizeFilters=true&autoCorrect=true&timeZone=Europe%2FBerlin&translatedTerms=' . rawurlencode('Wasserpumpe|pump');
        $this->callApi('GET', $path, null, $claims);
        $durations = [];
        $serverTiming = '';
        for ($run = 0; $run < 5; ++$run) {
            $startedAt = hrtime(true);
            $response = $this->callApi('GET', $path, null, $claims);
            $durations[] = (hrtime(true) - $startedAt) / 1_000_000;
            $this->assertSame(200, $response->getStatusCode());
            $serverTiming = (string)$response->headers->get('Server-Timing');
        }
        sort($durations);
        fwrite(STDERR, "\n[all-spaces search, 12 spaces x 20 files, median of 5] " . round($durations[2], 1) . " ms; Server-Timing: " . $serverTiming . "\n");
        foreach (['spaces', 'run', 'spelling', 'folders', 'placeCounts', 'facets', 'total', 'content-names', 'content-embed', 'content-index', 'content-translated', 'content-accept', 'content-rank', 'content-passages'] as $stage) {
            $this->assertStringContainsString($stage . ';dur=', $serverTiming);
        }
        $answer = json_decode((string)$this->callApi('GET', $path, null, $claims)->getContent(), true);
        $allSpacesCount = null;
        foreach ($answer['placeCounts']['elements'] ?? [] as $placeCount) {
            if ($placeCount['kind'] === 'ALL_SPACES') {
                $allSpacesCount = $placeCount['count'];
            }
        }
        $this->assertSame(240, $allSpacesCount, 'the page\'s run of 400 candidates counts every searched space');
        if (property_exists(DriveSearchResult::class, 'skippedStages')) {
            $this->assertSame([], $answer['skippedStages'] ?? null, 'a complete answer skips nothing');
            $this->assertStringContainsString('content-rank;dur=', (string)($answer['searchTimings'] ?? ''), 'the stages on the answer too');
        }
        // the page's run counts and gives the facets: no second or third run
        preg_match('/placeCounts;dur=(\d+)/', $serverTiming, $placeCountsMatch);
        preg_match('/(?<![a-z-])run;dur=(\d+)/', $serverTiming, $runMatch);
        $this->assertLessThan(max(20, (int)$runMatch[1] / 2), (int)$placeCountsMatch[1], 'place counts reuse the page\'s run');
    }

    protected function getBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    /** Runs the index jobs and the text jobs they ask for until no task is left (the consumers of drive_index, drive_derive) */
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
            $this->runDeriveJobs();
            $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_index']);
        }
        $this->assertSame(0, (int)$connection->fetchOne('SELECT count(*) FROM "' . $tableName . '"'), 'every index task is done: ' . json_encode($connection->fetchAllAssociative('SELECT * FROM "' . $tableName . '"')));
    }

    /** Runs the text jobs waiting on drive_derive (its consumer) and removes them */
    protected function runDeriveJobs(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach ($connection->fetchAllAssociative('SELECT "body" FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_derive']) as $row) {
            $body = json_decode((string)$row['body'], true);
            $fields = is_array($body['fields'] ?? null) ? $body['fields'] : (is_array($body) ? $body : []);
            if (isset($fields['driveBlobId'])) {
                $this->getDocumentTextService()->deriveTextOfBlob((int)$fields['driveBlobId'], (string)($fields['fileName'] ?? ''));
            }
        }
        $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_derive']);
    }

    /** A PDF of two pages, each with one line of text (Helvetica): a text layer pdftotext reads */
    public static function buildTwoPagePdf(string $firstPageText, string $secondPageText): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
        ];
        foreach ([$firstPageText, $secondPageText] as $pageIndex => $pageText) {
            $pageObjectNumber = 3 + $pageIndex * 2;
            $stream = 'BT /F1 14 Tf 72 720 Td (' . addcslashes($pageText, '()\\') . ') Tj ET';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ' . ($pageObjectNumber + 1) . ' 0 R /Resources << /Font << /F1 7 0 R >> >> >>';
            $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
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

    /** @return int[][] the [start, length] of each highlighted range of an answer */
    protected static function findRanges(?array $driveTextRanges): array
    {
        return array_map(static fn (array $range): array => [$range['start'], $range['length']], static::elements($driveTextRanges));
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

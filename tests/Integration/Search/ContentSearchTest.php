<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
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
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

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

    protected function getDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }
}

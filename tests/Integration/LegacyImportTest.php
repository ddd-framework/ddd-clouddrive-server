<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyExportBundle;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyImportReport;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveLegacyImportService;
use DDD\Domain\CloudDrive\Services\Server\DriveObjectImportService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveReconcileService;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\ObjectStorageService;
use DDD\Symfony\Commands\CloudDrive\DriveImportLegacy;
use DDD\Symfony\Commands\CloudDrive\DriveImportObjects;
use DDD\Symfony\Commands\CloudDrive\DriveReconcile;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:drive:import-0.9 and app:drive:import-objects: a 0.9 export (rows of the embedded drive's tables and the host's
 * anchors) into an empty service, the objects from the old store, then the service reads them as its own.
 */
class LegacyImportTest extends ServerApiTestCase
{
    public const string SOURCE_STORE_NAME = 'legacysource';

    protected ?string $sourceStoreDirectory = null;

    protected function tearDown(): void
    {
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $objectStorageService->setObjectStorage(static::SOURCE_STORE_NAME, null);
        if ($this->sourceStoreDirectory !== null && is_dir($this->sourceStoreDirectory)) {
            $this->deleteDirectory($this->sourceStoreDirectory);
        }
        parent::tearDown();
    }

    public function testADryRunWritesNothingAndTheImportTakesEveryRowWithKeysAndSequences(): void
    {
        $driveLegacyImportService = $this->getDriveLegacyImportService();
        $driveLegacyExportBundle = $driveLegacyImportService->parseBundleJson($this->buildExportJson());
        $epochBefore = $this->getDriveRestoreGenerationsService()->getCurrentEpoch();
        $connection = EntityManagerFactory::getInstance()->getConnection();

        $dryRunReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, true);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_DRY_RUN, $dryRunReport->outcome, implode("\n", $dryRunReport->problems));
        $this->assertSame(3, $dryRunReport->tableCounts->findCountOfTable('DriveNodes')?->importedRows);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveSpaces"'), 'a dry run keeps nothing');
        $this->assertSame($epochBefore, $this->getDriveRestoreGenerationsService()->getCurrentEpoch());

        $importReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_IMPORTED, $importReport->outcome, implode("\n", $importReport->problems));
        $this->assertNotSame($epochBefore, $importReport->epochAfter, 'a new epoch: host cursors from before are refused');

        $space = $connection->fetchAssociative('SELECT * FROM "DriveSpaces" WHERE "id" = 10');
        $this->assertSame('area:7:files', $space['spaceKey']);
        $this->assertSame('account:3', $space['ownerPrincipalKey'], 'the owner from the 0.9 accountId');
        $this->assertSame(2, (int)$space['changeSeq']);
        $this->assertSame('person:9', $connection->fetchOne('SELECT "ownerPrincipalKey" FROM "DriveSpaces" WHERE "id" = 11'), 'the anchor\'s owner wins');
        $this->assertSame(['area:7'], $connection->fetchFirstColumn('SELECT "scopeKey" FROM "DriveSpaceScopeKeys" WHERE "driveSpaceId" = 10'));
        $this->assertSame('account:4', $connection->fetchOne('SELECT "createdByPrincipalKey" FROM "DriveNodes" WHERE "id" = 101'));
        $this->assertSame('account:4', $connection->fetchOne('SELECT "authorPrincipalKey" FROM "DriveFileVersions" WHERE "id" = 200'));
        $this->assertNull($connection->fetchOne('SELECT "multipartUploadId" FROM "DriveBlobs" WHERE "id" = 301'));
        $this->assertSame([1, 2], array_map('intval', $connection->fetchFirstColumn('SELECT "spaceSeq" FROM "DriveChangeEvents" WHERE "driveSpaceId" = 10 ORDER BY "id"')));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "txid" IS NOT NULL'));
        $this->assertSame(1, (int)$connection->fetchOne('SELECT "changeCursor" FROM "DriveWorkingCopies" WHERE "id" = 50'), 'the 0.9 cursor (event id 1000) is spaceSeq 1');

        // the next rows get ids past the imported ones
        $this->assertSame(102, (int)$connection->fetchOne('SELECT MAX("id") FROM "DriveNodes"'));
        $newSpace = $this->createSpace('fresh', ['fresh']);
        $this->assertGreaterThan(11, (int)$newSpace['id']);
        $this->assertGreaterThan(102, (int)$newSpace['rootNodeId']);

        $verifyReport = $driveLegacyImportService->verifyBundle($driveLegacyExportBundle);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_VERIFIED, $verifyReport->outcome, implode("\n", $verifyReport->problems));
        $againReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_ALREADY_IMPORTED, $againReport->outcome, implode("\n", $againReport->problems));

        $connection->executeStatement('UPDATE "DriveNodes" SET "name" = \'changed.txt\', "nameSlot" = \'changed.txt\' WHERE "id" = 101');
        $driftReport = $driveLegacyImportService->verifyBundle($driveLegacyExportBundle);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $driftReport->outcome);
        $this->assertContains('DriveNodes 101: name differs', $driftReport->problems);
    }

    public function testAnotherExportIntoAFilledServiceAndABrokenExportAreRefusedWithoutWriting(): void
    {
        $driveLegacyImportService = $this->getDriveLegacyImportService();
        $connection = EntityManagerFactory::getInstance()->getConnection();

        $brokenJson = $this->buildExportJson(['DriveFileVersions' => [$this->buildVersionRow(200, 101, 999)]]);
        $brokenReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($brokenJson), false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $brokenReport->outcome);
        $this->assertContains('version 200: blob 999 does not exist', $brokenReport->problems);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveSpaces"'));

        $duplicateNameJson = $this->buildExportJson(['DriveNodes' => [
            $this->buildNodeRow(100, 10, null, 'FOLDER', ''),
            $this->buildNodeRow(101, 10, 100, 'FILE', 'same.txt', 200),
            $this->buildNodeRow(102, 11, null, 'FOLDER', ''),
            $this->buildNodeRow(103, 10, 100, 'FILE', 'same.txt'),
        ]]);
        try {
            $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($duplicateNameJson), false);
            $this->fail('a row the database refuses fails the whole import');
        } catch (\Throwable $throwable) {
            $this->assertStringContainsString('DriveNodes_uniq_dri_par_nam', $throwable->getMessage());
        }
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveNodes"'), 'one transaction: nothing kept');

        $this->assertSame('DriveSpaces row 0: columns none missing, legacyColumn unknown (the export must hold exactly the 0.9 columns).', $this->catchMessageOfParse($this->buildExportJson(['DriveSpaces' => [$this->buildSpaceRow(10, 3) + ['legacyColumn' => 1]]])));

        $this->createSpace('shared-documents', ['shared-documents']);
        $filledReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $filledReport->outcome);
        $this->assertMatchesRegularExpression('/hold \\d+ rows that are not this export/', $filledReport->problems[0]);

        $wrongDatabaseReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false, 'some_other_database');
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $wrongDatabaseReport->outcome);
        $sourceDatabaseReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false, null, 'source_db_b');
        $this->assertContains('the export comes from database source_db_a, expected source_db_b', $sourceDatabaseReport->problems);

        $currentDatabaseName = (string)$connection->fetchOne('SELECT current_database()');
        $wipedReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false, $currentDatabaseName);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_IMPORTED, $wipedReport->outcome, implode("\n", $wipedReport->problems));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveSpaces" WHERE "spaceKey" = \'shared-documents\''), 'the development wipe emptied the service first');
    }

    public function testTheObjectsComeFromTheOldStoreCheckedAndTheServiceServesTheImportedDrive(): void
    {
        $driveLegacyImportService = $this->getDriveLegacyImportService();
        $sourceObjectStorage = $this->installSourceStore();
        $sourceObjectStorage->putObject('10/2026/300-aaaa', 'hello from 0.9', 'text/plain');
        $sourceObjectStorage->putObject(DriveOfficeRenditionsService::buildRenditionStorageKey('10/2026/300-aaaa'), '%PDF rendition');
        $sourceObjectStorage->putObject('10/2026/302-cccc', 'not what the blob says');
        $importReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_IMPORTED, $importReport->outcome, implode("\n", $importReport->problems));

        /** @var DriveObjectImportService $driveObjectImportService */
        $driveObjectImportService = DDDService::instance()->getService(DriveObjectImportService::class);
        $dryRunReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, true);
        $this->assertSame(2, $dryRunReport->copiedObjects, implode("\n", $dryRunReport->lines));
        $this->assertSame(1, $dryRunReport->copiedDerivedObjects, 'the rendition, found in the source first');
        $this->assertSame(1, $dryRunReport->countCopiedBlobObjects());
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists('10/2026/300-aaaa'), 'a dry run writes nothing');

        $copyReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, false);
        $this->assertSame(2, $copyReport->copiedObjects, implode("\n", $copyReport->lines));
        $this->assertSame(1, $copyReport->skippedBlobs, 'the unfinished upload has no object');
        $this->assertSame(1, $copyReport->mismatchedObjects, 'blob 302: the source differs from its sha256');
        $this->assertNotSame([], array_filter($copyReport->lines, static fn (string $line): bool => str_contains($line, 'blob 302') && str_contains($line, 'source object (17 bytes')), 'read up to one byte past the 16 the blob says, never the whole 22: ' . implode("\n", $copyReport->lines));
        $this->assertSame(1, $copyReport->copiedDerivedObjects);
        $this->assertTrue($copyReport->hasProblems());
        $this->assertStringContainsString(
            '3 blobs checked: 1 copied, 0 already present, 1 skipped by state, 0 missing in the source, 1 mismatched, 0 failed; 2 objects copied (1 derived), 0 derived already present, 0 derived failed',
            (string)end($copyReport->lines)
        );
        $this->assertSame('%PDF rendition', $driveBlobsService->getObjectStorage()->getObjectContent(DriveOfficeRenditionsService::buildRenditionStorageKey('10/2026/300-aaaa')));
        $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists('10/2026/302-cccc'), 'a differing object is never written');

        $againReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, false, true);
        $this->assertSame(0, $againReport->copiedObjects);
        $this->assertSame(1, $againReport->presentObjects);
        $this->assertSame(1, $againReport->presentDerivedObjects, 'the rendition is in both stores');

        // a derived object the source lacks is settled by the source alone: the drive's store is not asked, nothing counted
        $driveBlobsService->getObjectStorage()->putObject(DriveBlobsService::buildSanitizedSvgStorageKey('10/2026/300-aaaa'), '<svg/>');
        $sourceFirstReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, true);
        $this->assertSame(1, $sourceFirstReport->presentDerivedObjects, implode("\n", $sourceFirstReport->lines));
        $this->assertSame(0, $sourceFirstReport->copiedDerivedObjects);
        $driveBlobsService->getObjectStorage()->deleteObject(DriveBlobsService::buildSanitizedSvgStorageKey('10/2026/300-aaaa'));

        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        $reconcileLines = $driveReconcileService->reconcileBlobObjects(false, 100000, true);
        $this->assertStringContainsString('blob 302', $reconcileLines[0], 'the blob without its object is reported');
        $this->assertStringContainsString('2 blobs checked, 1 without their object, 0 with other content', (string)end($reconcileLines));
        $driveBlobsService->getObjectStorage()->putObject('10/2026/300-aaaa', 'hello from 0.!');
        $corruptedReconcileLines = $driveReconcileService->reconcileBlobObjects(false, 100000, true);
        $this->assertStringContainsString('1 with other content', (string)end($corruptedReconcileLines));
        $driveBlobsService->getObjectStorage()->putObject('10/2026/300-aaaa', 'hello from 0.9');

        // the imported drive read as the service's own: rights by the anchor's scope key, bytes, history
        $readerClaims = static::writerClaims('account:4', ['area:7'], ['READ']);
        $children = static::json($this->callApi('GET', '/api/drive/spaces/10/children?folderNodeId=100', null, $readerClaims));
        $this->assertSame(['hello.txt'], array_column(static::elements($children['driveNodes']), 'name'));
        $this->assertSame('hello from 0.9', static::body($this->callApi('GET', '/api/drive/nodes/101/bytes', null, $readerClaims)));
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/101/bytes', null, static::writerClaims('account:4', ['area:8'], ['READ']))->getStatusCode());
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/11/children?folderNodeId=102', null, $readerClaims)->getStatusCode(), 'a space without scope keys only for unrestricted callers');

        // the feed holds none of the imported history, only what the service does from now on
        $feed = static::json($this->callApi('GET', '/api/drive/changes?limit=500', null, static::systemClaims()));
        $this->assertSame([], static::elements($feed['driveChangeEvents']));
        $writerClaims = static::writerClaims('account:4', ['area:7'], ['WRITE']);
        $this->uploadFile(10, 'after.txt', 'written in the service', $writerClaims);
        $feed = static::json($this->callApi('GET', '/api/drive/changes?limit=500', null, static::systemClaims()));
        $this->assertNotSame([], static::elements($feed['driveChangeEvents']));
        $this->assertSame([1, 2, 3], array_slice(array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn('SELECT "spaceSeq" FROM "DriveChangeEvents" WHERE "driveSpaceId" = 10 ORDER BY "spaceSeq"')), 0, 3), 'spaceSeq goes on after the imported ones');
    }

    /**
     * 0.9 had no foreign keys: rows of a deleted space stay behind. History and rows nothing points to are left out and
     * named; a version or working copy entry that points to such a row refuses the import.
     */
    public function testRowsOfADeletedSpaceAreLeftOutAndReferencedOnesRefused(): void
    {
        $driveLegacyImportService = $this->getDriveLegacyImportService();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $leftOverTables = $this->buildLeftOverTables();
        $leftOverJson = $this->buildExportJson($leftOverTables);
        $driveLegacyExportBundle = $driveLegacyImportService->parseBundleJson($leftOverJson);

        $driveLegacySkippedRows = $driveLegacyImportService->findSkippedRows($driveLegacyExportBundle);
        $this->assertSame([700, 701], $driveLegacySkippedRows->findRowIdsOfTable('DriveNodes'));
        $this->assertSame([4633, 4799], $driveLegacySkippedRows->findRowIdsOfTable('DriveBlobs'));
        $this->assertSame([2000], $driveLegacySkippedRows->findRowIdsOfTable('DriveChangeEvents'));
        $this->assertSame([2], $driveLegacySkippedRows->findRowIdsOfTable('DriveActivityEvents'));
        $this->assertSame([51], $driveLegacySkippedRows->findRowIdsOfTable('DriveWorkingCopies'));

        $dryRunReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, true);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_DRY_RUN, $dryRunReport->outcome, implode("\n", $dryRunReport->problems));
        $this->assertContains('left out, DriveBlobs of a space the export does not hold and nothing imported points to: 2 (4633, 4799)', $dryRunReport->lines);

        $importReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_IMPORTED, $importReport->outcome, implode("\n", $importReport->problems));
        $blobCount = $importReport->tableCounts->getByUniqueKey(\DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyImportTableCount::uniqueKeyStatic('DriveBlobs'));
        $this->assertSame([5, 2, 3], [$blobCount?->exportedRows, $blobCount?->skippedRows, $blobCount?->importedRows]);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveBlobs" WHERE "driveSpaceId" = 99'));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveNodes" WHERE "driveSpaceId" = 99'));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "driveSpaceId" = 99'));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveWorkingCopies" WHERE "id" = 51'));
        $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "id" = 1003'), 'history of a purged node in an existing space stays');
        $this->assertSame(3, (int)$connection->fetchOne('SELECT "changeSeq" FROM "DriveSpaces" WHERE "id" = 10'));

        $verifyReport = $driveLegacyImportService->verifyBundle($driveLegacyExportBundle);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_VERIFIED, $verifyReport->outcome, implode("\n", $verifyReport->problems));

        // the objects of left-out blobs are neither copied nor missing; reconcile sees only the imported blobs
        $sourceObjectStorage = $this->installSourceStore();
        $sourceObjectStorage->putObject('10/2026/300-aaaa', 'hello from 0.9');
        $sourceObjectStorage->putObject('10/2026/302-cccc', 'the real content');
        $sourceObjectStorage->putObject('99/2026/4633-dddd', 'left behind');
        /** @var DriveObjectImportService $driveObjectImportService */
        $driveObjectImportService = DDDService::instance()->getService(DriveObjectImportService::class);
        $copyReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, false);
        $this->assertFalse($copyReport->hasProblems(), implode("\n", $copyReport->lines));
        $this->assertSame(3, $copyReport->checkedBlobs);
        $this->assertSame(0, $copyReport->missingObjects);
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists('99/2026/4633-dddd'));
        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        $reconcileLines = $driveReconcileService->reconcileBlobObjects(false, 100000, true);
        $this->assertStringContainsString('2 blobs checked, 0 without their object, 0 with other content', (string)end($reconcileLines));

        // a version that points to a blob of the deleted space, an entry that points to its node: refused before anything
        // is written (the reference check runs before the check for an empty service)
        $referencedTables = $leftOverTables;
        $referencedTables['DriveFileVersions'][] = $this->buildVersionRow(203, 101, 4633, 3);
        $referencedTables['DriveWorkingCopyEntries'][0]['driveNodeId'] = 701;
        $referencedReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson($referencedTables)), true);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $referencedReport->outcome);
        $this->assertContains('blob 4633: its space does not exist, and a version or working copy entry points to the blob', $referencedReport->problems);
        $this->assertContains('node 701: space 99 does not exist, and a space, node, version or working copy entry points to the node', $referencedReport->problems);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveFileVersions" WHERE "id" = 203'));

        // a version of the deleted space itself is content, never left out
        $orphanVersionTables = $leftOverTables;
        $orphanVersion = $this->buildVersionRow(204, 701, 4799);
        $orphanVersion['driveSpaceId'] = 99;
        $orphanVersionTables['DriveFileVersions'][] = $orphanVersion;
        $orphanVersionReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson($orphanVersionTables)), true);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_REFUSED, $orphanVersionReport->outcome);
        $this->assertContains('version 204: space 99 does not exist', $orphanVersionReport->problems);
    }

    /**
     * The export's tables plus rows of a deleted space 99: a folder with a file, two blobs (one RELEASED, one PENDING),
     * a change and an access of it, a working copy; and a change in space 10 that names a purged node.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function buildLeftOverTables(): array
    {
        $tables = json_decode($this->buildExportJson(), true, 64, JSON_THROW_ON_ERROR)['tables'];
        $tables['DriveNodes'][] = $this->buildNodeRow(700, 99, null, 'FOLDER', '');
        $tables['DriveNodes'][] = $this->buildNodeRow(701, 99, 700, 'FILE', 'gone.txt');
        $tables['DriveBlobs'][] = $this->buildBlobRow(4633, 99, '99/2026/4633-dddd', 'RELEASED', 'left behind');
        $tables['DriveBlobs'][] = $this->buildBlobRow(4799, 99, '99/2026/4799-eeee', 'PENDING', 'also left');
        $tables['DriveChangeEvents'][] = $this->buildChangeRow(2000, 99, 701, 'CREATED');
        $tables['DriveChangeEvents'][] = $this->buildChangeRow(1003, 10, 999, 'CREATED');
        $leftOverActivity = $tables['DriveActivityEvents'][0];
        $leftOverActivity['id'] = 2;
        $leftOverActivity['driveSpaceId'] = 99;
        $leftOverActivity['driveNodeId'] = 701;
        $leftOverActivity['driveChangeEventId'] = 2000;
        $leftOverActivity['driveFileVersionId'] = null;
        $tables['DriveActivityEvents'][] = $leftOverActivity;
        $leftOverWorkingCopy = $tables['DriveWorkingCopies'][0];
        $leftOverWorkingCopy['id'] = 51;
        $leftOverWorkingCopy['driveSpaceId'] = 99;
        $leftOverWorkingCopy['workingCopyKey'] = 'ws-51';
        $tables['DriveWorkingCopies'][] = $leftOverWorkingCopy;
        return $tables;
    }

    /**
     * The dry run reads no object (HEAD: existence and size only), the real run compares the sha256; shards split the
     * blobs for processes side by side; the command prints a progress line.
     */
    public function testTheDryRunChecksByHeadAndShardsSplitTheBlobs(): void
    {
        $driveLegacyImportService = $this->getDriveLegacyImportService();
        $sourceObjectStorage = $this->installSourceStore();
        $sourceObjectStorage->putObject('10/2026/300-aaaa', 'hello from 0.9');
        $sourceObjectStorage->putObject('10/2026/302-cccc', 'THE REAL CONTENT');
        $importReport = $driveLegacyImportService->importBundle($driveLegacyImportService->parseBundleJson($this->buildExportJson()), false);
        $this->assertSame(DriveLegacyImportReport::OUTCOME_IMPORTED, $importReport->outcome, implode("\n", $importReport->problems));
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $driveBlobsService->getObjectStorage()->deleteObjects(['10/2026/300-aaaa', '10/2026/302-cccc']);

        /** @var DriveObjectImportService $driveObjectImportService */
        $driveObjectImportService = DDDService::instance()->getService(DriveObjectImportService::class);
        $dryRunReport = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, true);
        $this->assertSame(2, $dryRunReport->copiedObjects, 'same size, other bytes: the dry run does not read them');
        $this->assertSame(0, $dryRunReport->mismatchedObjects);
        $this->assertSame(30, $dryRunReport->transferredBytes);
        $this->assertStringContainsString('existence and size by HEAD, sha256 at the real run', (string)end($dryRunReport->lines));

        $shardReports = [];
        foreach ([0, 1] as $shardIndex) {
            $shardReports[] = $driveObjectImportService->copyBlobObjectsFromStore(static::SOURCE_STORE_NAME, false, false, 100000, null, $shardIndex, 2);
        }
        $this->assertSame(3, $shardReports[0]->checkedBlobs + $shardReports[1]->checkedBlobs, 'each blob in exactly one shard');
        $this->assertSame(1, $shardReports[0]->copiedObjects + $shardReports[1]->copiedObjects);
        $this->assertSame(1, $shardReports[0]->mismatchedObjects + $shardReports[1]->mismatchedObjects, 'the real run compares the sha256');
        $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists('10/2026/302-cccc'));
        $driveBlobsService->getObjectStorage()->putObject('10/2026/302-cccc', 'the real content');

        $objectsCommandTester = new CommandTester(new DriveImportObjects());
        $this->assertSame(Command::INVALID, $objectsCommandTester->execute(['--sourceStore' => static::SOURCE_STORE_NAME, '--shard' => '2/2']));
        $this->assertSame(Command::SUCCESS, $objectsCommandTester->execute(['--sourceStore' => static::SOURCE_STORE_NAME, '--dryRun' => true, '--shard' => '0/1']));
        $this->assertStringContainsString('3 blobs checked', $objectsCommandTester->getDisplay());
    }

    public function testTheCommandsImportVerifyAndCopyWithExitCodes(): void
    {
        $exportFilePath = (string)tempnam(sys_get_temp_dir(), 'drive-export-');
        file_put_contents($exportFilePath, $this->buildExportJson());
        $sourceObjectStorage = $this->installSourceStore();
        $sourceObjectStorage->putObject('10/2026/300-aaaa', 'hello from 0.9');
        $sourceObjectStorage->putObject('10/2026/302-cccc', 'the real content');
        try {
            $importCommandTester = new CommandTester(new DriveImportLegacy());
            $this->assertSame(Command::SUCCESS, $importCommandTester->execute(['file' => $exportFilePath, '--dryRun' => true]));
            $this->assertStringContainsString('DRY_RUN', $importCommandTester->getDisplay());
            $this->assertSame(Command::FAILURE, $importCommandTester->execute(['file' => $exportFilePath, '--verify' => true]), 'nothing imported yet');
            $this->assertSame(Command::SUCCESS, $importCommandTester->execute(['file' => $exportFilePath, '--expectSourceDatabase' => 'source_db_a']));
            $this->assertStringContainsString('IMPORTED', $importCommandTester->getDisplay());
            $this->assertStringContainsString('DriveNodes', $importCommandTester->getDisplay());
            $this->assertSame(Command::SUCCESS, $importCommandTester->execute(['file' => $exportFilePath, '--verify' => true]));
            $this->assertSame(Command::SUCCESS, $importCommandTester->execute(['file' => $exportFilePath]), 'a second run verifies');
            $this->assertStringContainsString('ALREADY_IMPORTED', $importCommandTester->getDisplay());

            $objectsCommandTester = new CommandTester(new DriveImportObjects());
            $this->assertSame(Command::INVALID, $objectsCommandTester->execute([]));
            $this->assertSame(Command::FAILURE, $objectsCommandTester->execute(['--sourceStore' => 'clouddrive']), 'the drive\'s own store is no source');
            $this->assertSame(Command::SUCCESS, $objectsCommandTester->execute(['--sourceStore' => static::SOURCE_STORE_NAME]));
            // the drive's test store lives for the whole process: an earlier test may have copied blob 300 already
            $this->assertMatchesRegularExpression('/3 blobs checked: \\d+ copied, \\d+ already present, 1 skipped by state, 0 missing in the source, 0 mismatched, 0 failed; \\d+ objects copied \\(0 derived\\)/', $objectsCommandTester->getDisplay());

            $reconcileCommandTester = new CommandTester(new DriveReconcile());
            $this->assertSame(Command::SUCCESS, $reconcileCommandTester->execute(['--verifyContent' => true]));
            $this->assertStringContainsString('2 blobs checked, 0 without their object, 0 with other content', $reconcileCommandTester->getDisplay());

            // one object with other bytes of the same size: --verifyContent fails with exit 1 on this single finding
            /** @var DriveBlobsService $driveBlobsService */
            $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
            $driveBlobsService->getObjectStorage()->putObject('10/2026/300-aaaa', 'hello from 0.!');
            try {
                $this->assertSame(Command::FAILURE, $reconcileCommandTester->execute(['--verifyContent' => true]));
                $this->assertStringContainsString('2 blobs checked, 0 without their object, 1 with other content', $reconcileCommandTester->getDisplay());
                $this->assertSame(Command::SUCCESS, $reconcileCommandTester->execute([]), 'without --verifyContent only presence and size count');
            } finally {
                $driveBlobsService->getObjectStorage()->putObject('10/2026/300-aaaa', 'hello from 0.9');
            }
        } finally {
            unlink($exportFilePath);
        }
    }

    protected function installSourceStore(): FilesystemObjectStorage
    {
        $this->sourceStoreDirectory = sys_get_temp_dir() . '/ddd-clouddrive-legacy-source-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->sourceStoreDirectory, 0700, true);
        $sourceObjectStorage = new FilesystemObjectStorage($this->sourceStoreDirectory, 'old-prefix/');
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $objectStorageService->setObjectStorage(static::SOURCE_STORE_NAME, $sourceObjectStorage);
        return $sourceObjectStorage;
    }

    protected function deleteDirectory(string $directoryPath): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directoryPath, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $fileInfo) {
            $fileInfo->isDir() ? rmdir($fileInfo->getPathname()) : unlink($fileInfo->getPathname());
        }
        rmdir($directoryPath);
    }

    protected function catchMessageOfParse(string $json): string
    {
        try {
            $this->getDriveLegacyImportService()->parseBundleJson($json);
        } catch (\Throwable $throwable) {
            return $throwable->getMessage();
        }
        return 'no error';
    }

    /**
     * Two spaces of a 0.9 drive: space 10 (anchored: key, scope key) with a folder, a released file, a blob in its
     * upload and one whose object differs; space 11 with an owner from its anchor; changes, an access, a working copy.
     *
     * @param array<string, array<int, array<string, mixed>>> $replacedTables
     */
    protected function buildExportJson(array $replacedTables = []): string
    {
        $tables = [
            'DriveSpaces' => [$this->buildSpaceRow(10, 3), $this->buildSpaceRow(11, 5, 102)],
            'DriveNodes' => [
                $this->buildNodeRow(100, 10, null, 'FOLDER', ''),
                $this->buildNodeRow(101, 10, 100, 'FILE', 'hello.txt', 200),
                $this->buildNodeRow(102, 11, null, 'FOLDER', ''),
            ],
            'DriveFileVersions' => [$this->buildVersionRow(200, 101, 300), $this->buildVersionRow(202, 101, 302, 2)],
            'DriveBlobs' => [
                $this->buildBlobRow(300, 10, '10/2026/300-aaaa', 'RELEASED', 'hello from 0.9'),
                $this->buildBlobRow(301, 10, '10/2026/301-bbbb', 'UPLOADING', null),
                $this->buildBlobRow(302, 10, '10/2026/302-cccc', 'RELEASED', 'the real content'),
            ],
            'DriveChangeEvents' => [
                $this->buildChangeRow(1000, 10, 101, 'CREATED'),
                $this->buildChangeRow(1001, 11, null, 'CREATED'),
                $this->buildChangeRow(1002, 10, 101, 'VERSION_ADDED'),
            ],
            'DriveActivityEvents' => [[
                'id' => 1, 'driveSpaceId' => 10, 'driveNodeId' => 101, 'driveChangeEventId' => null, 'eventType' => 'VIEWED',
                'driveFileVersionId' => 200, 'actorAccountId' => 4, 'onBehalfOfAccountId' => null, 'audience' => 'INTERNAL',
                'contentVariant' => 'ORIGINAL', 'detail' => null, 'clientIp' => null, 'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
            ]],
            'DriveWorkingCopies' => [['id' => 50, 'driveSpaceId' => 10, 'workingCopyKey' => 'ws-50', 'changeCursor' => 1000, 'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00']],
            'DriveWorkingCopyEntries' => [[
                'id' => 60, 'driveWorkingCopyId' => 50, 'driveSpaceId' => 10, 'path' => 'hello.txt', 'changeKind' => 'MODIFIED', 'previousPath' => null,
                'driveNodeId' => 101, 'baseVersionId' => 200, 'stagedDriveBlobId' => null, 'conflictReason' => null, 'conflictVersionId' => null,
                'conversationKey' => null, 'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
            ]],
        ];
        $blobRows = $tables['DriveBlobs'];
        $blobRows[1]['multipartUploadId'] = 'old-upload-1';
        $tables['DriveBlobs'] = $blobRows;
        $tables = array_replace($tables, $replacedTables);
        return json_encode([
            'format' => DriveLegacyExportBundle::FORMAT,
            'formatVersion' => DriveLegacyExportBundle::FORMAT_VERSION,
            'exportedAt' => '2026-12-02 12:00:00',
            'sourceDatabase' => 'source_db_a',
            'accountPrincipalKeyPrefix' => 'account:',
            'tables' => $tables,
            'spaceAnchors' => [
                ['driveSpaceId' => 10, 'spaceKey' => 'area:7:files', 'scopeKeys' => ['area:7'], 'ownerPrincipalKey' => null],
                ['driveSpaceId' => 11, 'spaceKey' => null, 'scopeKeys' => [], 'ownerPrincipalKey' => 'person:9'],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function buildSpaceRow(int $spaceId, int $accountId, ?int $rootNodeId = null): array
    {
        return [
            'id' => $spaceId, 'accountId' => $accountId, 'spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Space ' . $spaceId,
            'rootNodeId' => $rootNodeId ?? 100, 'quotaBytes' => null, 'maxFileSizeBytes' => null, 'usedBytes' => $spaceId === 10 ? 14 : 0,
            'fileCount' => $spaceId === 10 ? 1 : 0, 'folderCount' => 1, 'scratchKey' => null, 'isAudienceWriteLocked' => 0,
            'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
        ];
    }

    /** @return array<string, mixed> */
    protected function buildNodeRow(int $nodeId, int $spaceId, ?int $parentNodeId, string $nodeType, string $name, ?int $currentVersionId = null): array
    {
        return [
            'id' => $nodeId, 'driveSpaceId' => $spaceId, 'parentNodeId' => $parentNodeId, 'nodeType' => $nodeType, 'name' => $name,
            'nameSlot' => $name, 'nameFolded' => strtolower($name), 'linkTargetNodeId' => null, 'currentVersionId' => $currentVersionId,
            'latestVersionId' => $currentVersionId, 'versionNumber' => $currentVersionId !== null ? 1 : null,
            'sizeBytes' => $currentVersionId !== null ? 14 : null, 'contentType' => $currentVersionId !== null ? 'text/plain' : null,
            'sha256' => $currentVersionId !== null ? hash('sha256', 'hello from 0.9') : null, 'tags' => null, 'description' => null,
            'isSystem' => false, 'isContentUntrusted' => 'f', 'origin' => 'UPLOAD', 'copiedFromNodeId' => null, 'copiedFromVersionId' => null,
            'childCount' => $nodeType === 'FOLDER' && $spaceId === 10 ? 1 : 0, 'expiresAt' => null, 'trashedAt' => null, 'trashedByAccountId' => null,
            'trashedWithNodeId' => null, 'createdByAccountId' => 4, 'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
        ];
    }

    /** @return array<string, mixed> */
    protected function buildVersionRow(int $versionId, int $nodeId, int $blobId, int $versionNumber = 1): array
    {
        return [
            'id' => $versionId, 'driveSpaceId' => 10, 'driveNodeId' => $nodeId, 'versionNumber' => $versionNumber, 'driveBlobId' => $blobId,
            'sizeBytes' => 14, 'contentType' => 'text/plain', 'sha256' => hash('sha256', 'hello from 0.9'), 'comment' => null, 'origin' => 'UPLOAD',
            'isContentUntrusted' => false, 'authorAccountId' => 4, 'onBehalfOfAccountId' => null, 'conversationKey' => null,
            'copiedFromVersionId' => null, 'importSourceName' => null, 'importSourceReference' => null, 'importAgentConnectionId' => null,
            'importProvider' => null, 'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
        ];
    }

    /** @return array<string, mixed> */
    protected function buildBlobRow(int $blobId, int $spaceId, string $storageKey, string $state, ?string $content): array
    {
        return [
            'id' => $blobId, 'driveSpaceId' => $spaceId, 'storageKey' => $storageKey, 'state' => $state,
            'sizeBytes' => $content !== null ? strlen($content) : 0, 'sha256' => $content !== null ? hash('sha256', $content) : null,
            'contentMd5' => null, 'contentType' => 'text/plain', 'multipartUploadId' => null, 'idempotencyKey' => null, 'stateReason' => null,
            'stateReasonCode' => null, 'scanLimitBytes' => null, 'expiresAt' => null, 'ingestDispatchedAt' => null, 'ingestHandledAt' => null,
            'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
        ];
    }

    /** @return array<string, mixed> */
    protected function buildChangeRow(int $changeId, int $spaceId, ?int $nodeId, string $eventType): array
    {
        return [
            'id' => $changeId, 'driveSpaceId' => $spaceId, 'driveNodeId' => $nodeId, 'eventType' => $eventType, 'driveFileVersionId' => null,
            'path' => '/hello.txt', 'previousPath' => null, 'actorAccountId' => 4, 'workingCopyKey' => null,
            'created' => '2026-11-20 10:00:00', 'updated' => '2026-11-20 10:00:00',
        ];
    }

    protected function getDriveLegacyImportService(): DriveLegacyImportService
    {
        /** @var DriveLegacyImportService $driveLegacyImportService */
        $driveLegacyImportService = DDDService::instance()->getService(DriveLegacyImportService::class);
        return $driveLegacyImportService;
    }

    protected function getDriveRestoreGenerationsService(): DriveRestoreGenerationsService
    {
        /** @var DriveRestoreGenerationsService $driveRestoreGenerationsService */
        $driveRestoreGenerationsService = DDDService::instance()->getService(DriveRestoreGenerationsService::class);
        return $driveRestoreGenerationsService;
    }
}

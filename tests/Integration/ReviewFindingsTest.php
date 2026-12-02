<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveRunningOperation;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Throwable;

/**
 * The findings of the server review: each test failed before its fix.
 */
class ReviewFindingsTest extends ServerApiTestCase
{
    // 1. the working-copy token names its blob

    public function testWorkingCopyTokenCannotWriteAnotherUploadOfItsSpace(): void
    {
        $space = $this->createSpace('world:5', ['worldFiles:5']);
        $alice = static::writerClaims('account:1', ['worldFiles:5'], ['WRITE']);
        $agent = static::writerClaims('account:2', ['worldFiles:5'], ['WRITE']);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 5, 'contentType' => 'text/plain', 'fileName' => 'a.txt'], $alice, 'res'))['reservation'];
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $agent, 'wc'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 'x.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'contentType' => 'text/plain']]], $agent, 'stage'));
        $token = static::elements($staged['stagedUploads'])[0]['stagedBlob']['workingCopyToken'];
        $put = $this->callBytes('PUT', '/drive-content/workingCopies/blobs/' . $reservation['driveBlobId'] . '/content', 'EVIL!', ['X-Drive-Token' => $token]);
        $this->assertSame(403, $put->getStatusCode(), (string)$put->getContent());
        $this->assertSame('TOKEN_INVALID', static::json($put)['reasonCode'] ?? null);
        $complete = $this->callBytes('POST', '/drive-content/workingCopies/blobs/' . $reservation['driveBlobId'] . '/complete', null, ['X-Drive-Token' => $token]);
        $this->assertSame(403, $complete->getStatusCode(), 'I18 on a blob that is not this copy\'s');
    }

    public function testWorkingCopyTokenOfOneStagedBlobCannotWriteAnother(): void
    {
        $space = $this->createSpace('agentSpace:7', ['agentDrive:account:7']);
        $claims = static::writerClaims('account:7', ['agentDrive:account:7'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [
            ['path' => 'a.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'contentType' => 'text/plain'],
            ['path' => 'b.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'contentType' => 'text/plain'],
        ]], $claims, 'stage'));
        [$first, $second] = array_map(static fn(array $stagedUpload): array => $stagedUpload['stagedBlob'], static::elements($staged['stagedUploads']));
        $this->assertSame(403, $this->callBytes('PUT', (string)$second['contentUrl'], 'b', ['X-Drive-Token' => (string)$first['workingCopyToken']])->getStatusCode());
        $this->assertSame(200, $this->callBytes('PUT', (string)$second['contentUrl'], 'b', ['X-Drive-Token' => (string)$second['workingCopyToken']])->getStatusCode());
    }

    public function testRestoreGrantOnlyForBlobsOfTheCopyOrOfAVersion(): void
    {
        $space = $this->createSpace('agentSpace:8', ['agentDrive:account:8']);
        $claims = static::writerClaims('account:8', ['agentDrive:account:8'], ['WRITE']);
        $own = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/own', null, $claims, 'wc-own'))['driveWorkingCopy'];
        $other = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/other', null, $claims, 'wc-other'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $other['id'] . '/stage', ['changes' => [['path' => 'secret.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 6, 'contentType' => 'text/plain']]], $claims, 'stage-other'));
        $stagedBlob = static::elements($staged['stagedUploads'])[0]['stagedBlob'];
        $this->callBytes('PUT', (string)$stagedBlob['contentUrl'], 'secret', ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]);
        $this->callBytes('POST', (string)$stagedBlob['completeUrl'], null, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]);
        $foreignGrant = $this->callApi('POST', '/api/drive/workingCopies/' . $own['id'] . '/restoreGrants', ['driveBlobId' => $stagedBlob['driveBlobId'], 'fileName' => 'secret.txt'], $claims);
        $this->assertSame(404, $foreignGrant->getStatusCode(), 'a blob staged in another working copy');
        $file = $this->uploadFile((int)$space['id'], 'mine.txt', 'mine', $claims)['driveNode'];
        $versionBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ?', [(int)$file['id']]);
        $grant = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $own['id'] . '/restoreGrants', ['driveBlobId' => $versionBlobId, 'fileName' => 'mine.txt'], $claims))['grant'];
        $this->assertSame('mine', static::body($this->callBytes('GET', (string)$grant['url'], null, ['X-Drive-Token' => (string)$grant['workingCopyToken']])));
        $otherRead = $this->callBytes('GET', '/drive-content/workingCopies/blobs/' . $stagedBlob['driveBlobId'], null, ['X-Drive-Token' => (string)$grant['workingCopyToken']]);
        $this->assertSame(403, $otherRead->getStatusCode(), 'a restore token reads its own blob only');
    }

    // 2. store deletions only after the outer commit

    public function testPurgeInsideAnOpenTransactionKeepsTheObjectsUntilTheCommit(): void
    {
        $space = $this->createSpace('library', ['library']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $file = $this->uploadFile((int)$space['id'], 'gone.txt', 'gone soon', $manager)['driveNode'];
        $storageKey = static::findStorageKeyOfNode((int)$file['id']);
        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/trash', null, $manager, 'trash');
        $objectStorage = static::getBlobsService()->getObjectStorage();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            static::runAsSystem(fn() => static::getMaintenanceService()->purgeTrashedNodes(static::getSpacesService()->find((int)$space['id'], false), [(int)$file['id']]));
            $this->assertTrue($objectStorage->objectExists($storageKey), 'no store delete before the outer commit');
        } finally {
            $connection->rollBack();
            static::getAfterCommitService()->discardPending();
        }
        $this->assertTrue($objectStorage->objectExists($storageKey), 'a rolled back purge leaves the object');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/nodes/' . $file['id'], null, $manager)->getStatusCode());
        $purged = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/purge', ['driveNodeIds' => [$file['id']]], $manager, 'purge'));
        $this->assertSame(1, $purged['result']['processedCount']);
        $this->assertFalse($objectStorage->objectExists($storageKey), 'after the commit the object goes');
    }

    public function testEraseInsideAnOpenTransactionKeepsTheObjectsUntilTheCommit(): void
    {
        $space = $this->createSpace('erase-me', ['erase']);
        $claims = static::writerClaims('account:1', ['erase'], ['WRITE']);
        $file = $this->uploadFile((int)$space['id'], 'a.txt', 'erase content', $claims)['driveNode'];
        $storageKey = static::findStorageKeyOfNode((int)$file['id']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            static::runAsSystem(fn() => static::getMaintenanceService()->eraseSpace(static::getSpacesService()->find((int)$space['id'], false)));
            $this->assertTrue(static::getBlobsService()->getObjectStorage()->objectExists($storageKey));
        } finally {
            $connection->rollBack();
            static::getAfterCommitService()->discardPending();
        }
        $this->assertTrue(static::getBlobsService()->getObjectStorage()->objectExists($storageKey));
    }

    // 3. dedup against purge

    public function testAReferencedBlobIsNeverMarkedForPurge(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $file = $this->uploadFile((int)$space['id'], 'kept.txt', 'kept', $claims)['driveNode'];
        $blob = static::getBlobsService()->find(static::findBlobIdOfNode((int)$file['id']), false);
        static::getBlobsService()->markForPurge($blob);
        $this->assertSame(DriveBlob::STATE_RELEASED, static::findBlobState((int)$blob->id), 'a version still uses it');
    }

    public function testReusingAReleasedBlobLocksItAgainstThePurge(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $file = $this->uploadFile((int)$space['id'], 'same.txt', 'same bytes', $claims)['driveNode'];
        $blobId = static::findBlobIdOfNode((int)$file['id']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $otherConnection = static::createSecondConnection();
        $connection->beginTransaction();
        try {
            $reused = static::getBlobsService()->findReleasedBlobBySha256((int)$space['id'], hash('sha256', 'same bytes'));
            $this->assertSame($blobId, (int)$reused?->id);
            $otherConnection->beginTransaction();
            $isLocked = false;
            try {
                $otherConnection->fetchOne('SELECT "id" FROM "DriveBlobs" WHERE "id" = ? FOR UPDATE NOWAIT', [$blobId]);
            } catch (Throwable) {
                $isLocked = true;
            }
            $otherConnection->rollBack();
            $this->assertTrue($isLocked, 'the reused blob is held FOR SHARE until the commit');
        } finally {
            $connection->rollBack();
            $otherConnection->close();
        }
    }

    public function testCompletionOnABlobBeingPurgedIsRefused(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $this->uploadFile((int)$space['id'], 'first.txt', 'twin', $claims);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 4, 'contentType' => 'text/plain', 'fileName' => 'second.txt', 'sha256' => hash('sha256', 'twin')], $claims, 'res-known'))['reservation'];
        $this->assertTrue($reservation['isContentKnown']);
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveBlobs" SET "state" = ? WHERE "id" = ?', [DriveBlob::STATE_PURGING, (int)$reservation['driveBlobId']]);
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'second.txt'], $claims, 'complete-known');
        $this->assertSame(409, $complete->getStatusCode(), (string)$complete->getContent());
        $this->assertSame('BLOB_PURGED', static::json($complete)['reasonCode'] ?? null);
    }

    // 4. live nodes never go with a purge

    public function testWritesIntoATransferLockedFolderAreRefused(): void
    {
        $source = $this->createSpace('world:1', ['worldFiles:1']);
        $target = $this->createSpace('world:2', ['worldFiles:2']);
        $claims = static::writerClaims('account:1', ['worldFiles:1', 'worldFiles:2'], ['WRITE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/folders', ['name' => 'Projects'], $claims, 'f'))['driveNode'];
        $this->uploadFile((int)$source['id'], 'old.txt', 'old', $claims, ['folderNodeId' => $folder['id']], 'a');
        $outside = $this->uploadFile((int)$source['id'], 'outside.txt', 'outside', $claims, [], 'o')['driveNode'];
        $transfer = static::json($this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/nodes/transfer', ['driveNodeIds' => [$folder['id']], 'targetDriveSpaceId' => $target['id']], $claims, 't1'))['result'];
        $this->assertSame('PREPARED', $transfer['state']);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'new.txt'], $claims, 'res-late'))['reservation'];
        $this->callBytes('PUT', '/drive-content/uploads/content', 'new', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $late = $this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'new.txt', 'folderNodeId' => $folder['id']], $claims, 'late');
        $this->assertSame(409, $late->getStatusCode(), (string)$late->getContent());
        $this->assertSame('NODE_LOCKED_BY_TRANSFER', static::json($late)['reasonCode'] ?? null);
        $newFolder = $this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/folders', ['name' => 'Inner', 'parentNodeId' => $folder['id']], $claims, 'f-inner');
        $this->assertSame(409, $newFolder->getStatusCode(), (string)$newFolder->getContent());
        $moveIn = $this->callApi('POST', '/api/drive/nodes/' . $outside['id'] . '/move', ['targetFolderNodeId' => $folder['id']], $claims, 'mv-in');
        $this->assertSame(409, $moveIn->getStatusCode(), (string)$moveIn->getContent());
        $this->callApi('POST', '/api/drive/transfers/' . $transfer['driveTransferId'] . '/finalize', null, $claims, 'fin');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/nodes/' . $outside['id'], null, $claims)->getStatusCode());
    }

    public function testWritesIntoATrashedFolderAreRefused(): void
    {
        $space = $this->createSpace('library', ['library']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Old'], $manager, 'f'))['driveNode'];
        $file = $this->uploadFile((int)$space['id'], 'important.txt', 'keep me', $manager)['driveNode'];
        $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/trash', null, $manager, 'trash');
        $move = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/move', ['targetFolderNodeId' => $folder['id']], $manager, 'mv');
        $this->assertSame(409, $move->getStatusCode(), (string)$move->getContent());
        $this->assertSame('FOLDER_TRASHED', static::json($move)['reasonCode'] ?? null);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'late.txt'], $manager, 'res'))['reservation'];
        $this->callBytes('PUT', '/drive-content/uploads/content', 'new', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'late.txt', 'folderNodeId' => $folder['id']], $manager, 'complete');
        $this->assertSame(409, $complete->getStatusCode(), (string)$complete->getContent());
        $this->assertSame('FOLDER_TRASHED', static::json($complete)['reasonCode'] ?? null);
        $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/trash/empty', null, $manager, 'empty');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/nodes/' . $file['id'], null, $manager)->getStatusCode());
    }

    public function testTrashTakesTheWholeSubtreeAlong(): void
    {
        $space = $this->createSpace('library', ['library']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Big'], $manager, 'f'))['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement(
            'INSERT INTO "DriveNodes" ("driveSpaceId", "parentNodeId", "nodeType", "name", "nameSlot", "nameFolded", "isSystem", "isContentUntrusted", "childCount", "created", "updated")
             SELECT ?, ?, \'FOLDER\', \'c\' || g, \'c\' || g, \'c\' || g, false, false, 0, NOW(), NOW() FROM generate_series(1, 1005) g',
            [(int)$space['id'], (int)$folder['id']]
        );
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/trash', null, $manager, 'trash')->getStatusCode());
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveNodes" WHERE "parentNodeId" = ? AND "trashedAt" IS NULL', [(int)$folder['id']]));
        $this->assertSame(1005, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveNodes" WHERE "trashedWithNodeId" = ?', [(int)$folder['id']]));
    }

    public function testPurgeSkipsATrashedFolderThatHoldsALiveNode(): void
    {
        $space = $this->createSpace('library', ['library']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Old'], $manager, 'f'))['driveNode'];
        $file = $this->uploadFile((int)$space['id'], 'live.txt', 'live', $manager)['driveNode'];
        $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/trash', null, $manager, 'trash');
        // a live node below a trashed folder (written before the checks of finding 4a/4b existed)
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "parentNodeId" = ? WHERE "id" = ?', [(int)$folder['id'], (int)$file['id']]);
        $emptied = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/trash/empty', null, $manager, 'empty'));
        $this->assertSame(0, $emptied['result']['processedCount']);
        $this->assertCount(1, static::elements($emptied['result']['skipped']));
        $this->assertSame(200, $this->callApi('GET', '/api/drive/nodes/' . $file['id'], null, $manager)->getStatusCode());
    }

    // 5. the lease of an operation key

    public function testAnExpiredLeaseIsNoLongerTheOldHoldersToCompleteOrRelease(): void
    {
        $driveOperationsService = static::getOperationsService();
        $firstClaim = $driveOperationsService->claimOperation('test-host', 'lease-key', str_repeat('a', 64));
        $this->assertSame(DriveOperationsService::CLAIM_TAKEN, $firstClaim->claim);
        $firstToken = $firstClaim->leaseToken;
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveOperations" SET "leaseExpiresAt" = NOW() - INTERVAL \'1 minute\' WHERE "operationKey" = ?', ['lease-key']);
        $secondClaim = $driveOperationsService->claimOperation('test-host', 'lease-key', str_repeat('a', 64));
        $this->assertSame(DriveOperationsService::CLAIM_TAKEN, $secondClaim->claim);
        $secondToken = $secondClaim->leaseToken;
        $this->assertNotSame($firstToken, $secondToken);
        $driveOperationsService->releaseOperation('test-host', 'lease-key', (string)$firstToken);
        $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveOperations" WHERE "operationKey" = ?', ['lease-key']), 'the old holder gives nothing back');
        $this->expectException(\RuntimeException::class);
        $driveOperationsService->completeOperation('test-host', 'lease-key', (string)$firstToken, 200, 'RAW', []);
    }

    public function testTheLeaseIsExtendedOutsideTheWorksTransaction(): void
    {
        $driveOperationsService = static::getOperationsService();
        $leaseToken = $driveOperationsService->claimOperation('test-host', 'long-key', str_repeat('b', 64))->leaseToken;
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveOperations" SET "leaseExpiresAt" = NOW() + INTERVAL \'2 seconds\' WHERE "operationKey" = ?', ['long-key']);
        $driveOperationsService->startCurrentOperation(DriveRunningOperation::create('test-host', 'long-key', (string)$leaseToken));
        $connection->beginTransaction();
        try {
            $driveOperationsService->extendCurrentLease();
            $otherConnection = static::createSecondConnection();
            $secondsLeft = (int)$otherConnection->fetchOne('SELECT EXTRACT(EPOCH FROM ("leaseExpiresAt" - NOW())) FROM "DriveOperations" WHERE "operationKey" = ?', ['long-key']);
            $otherConnection->close();
            $this->assertGreaterThan(60, $secondsLeft, 'visible to other processes while the work still runs');
        } finally {
            $connection->rollBack();
            $driveOperationsService->endCurrentOperation();
        }
    }

    // 6. READ_ONLY reads write nothing

    public function testReadOnlyReadsWriteNoEventAndNoDerivedObject(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => strlen($svg), 'contentType' => 'image/svg+xml', 'fileName' => 'a.svg'], $writer, 'r'))['reservation'];
        $this->callBytes('PUT', '/drive-content/uploads/content', $svg, ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $node = static::json($this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'a.svg'], $writer, 'c'))['driveNode'];
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        $sequenceBefore = $driveChangesService->findNewestChangeId((int)$space['id']);
        $bytes = $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes?recordsAgentRead=true', null, $writer, null, [], ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(200, $bytes->getStatusCode());
        $this->assertSame($sequenceBefore, $driveChangesService->findNewestChangeId((int)$space['id']), 'D4 with READ_ONLY records no READ_BY_AGENT');
        $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'purpose' => 'INLINE'], $writer, null, [], ServerTestEnvironment::READ_ONLY_CREDENTIAL));
        $this->callBytes('GET', (string)$delivery['url'], null, [], ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $blob = static::getBlobsService()->find((int)$reservation['driveBlobId'], false);
        $this->assertFalse(static::getBlobsService()->getObjectStorage()->objectExists(DriveBlobsService::buildSanitizedSvgStorageKey((string)$blob->storageKey)), 'E4 with READ_ONLY writes no sanitised SVG');
    }

    // 7. a single PUT on a blob reserved for parts

    public function testASinglePutOnABlobReservedForPartsStoresTheWholeObject(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 5, 'contentType' => 'text/plain', 'fileName' => 'p.txt'], $claims, 'r'))['reservation'];
        $blob = static::getBlobsService()->find((int)$reservation['driveBlobId'], false);
        $blob->multipartUploadId = static::getBlobsService()->getStreamingObjectStorage()->createMultipartUpload((string)$blob->storageKey, 'text/plain');
        $blob->updatePartialIgnoringRights('multipartUploadId');
        $put = $this->callBytes('PUT', '/drive-content/uploads/content', 'whole', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        $this->assertNull(EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "multipartUploadId" FROM "DriveBlobs" WHERE "id" = ?', [(int)$blob->id]));
        $node = static::json($this->callApi('POST', '/api/drive/uploads/' . $blob->id . '/complete', ['name' => 'p.txt'], $claims, 'c'))['driveNode'];
        $this->assertSame('whole', static::body($this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims)));
    }

    // 8. a replayed stage mints fresh tokens and stores none

    public function testStageReplayMintsTokensAndStoresNone(): void
    {
        $space = $this->createSpace('agentSpace:9', ['agentDrive:account:9']);
        $claims = static::writerClaims('account:9', ['agentDrive:account:9'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $body = ['changes' => [['path' => 'r.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'contentType' => 'text/plain']]];
        $first = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', $body, $claims, 'stage-r'));
        $token = (string)static::elements($first['stagedUploads'])[0]['stagedBlob']['workingCopyToken'];
        $stored = (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "resultIds" FROM "DriveOperations" WHERE "operationKey" = ?', ['stage-r']);
        $this->assertStringNotContainsString($token, $stored);
        $this->assertStringNotContainsString('workingCopyToken', $stored);
        $replay = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', $body, $claims, 'stage-r');
        $this->assertSame('true', $replay->headers->get('X-Drive-Operation-Replayed'));
        $replayedBlob = static::elements(static::json($replay)['stagedUploads'])[0]['stagedBlob'];
        $this->assertSame((int)static::elements($first['stagedUploads'])[0]['stagedBlob']['driveBlobId'], (int)$replayedBlob['driveBlobId']);
        $this->assertSame(200, $this->callBytes('PUT', (string)$replayedBlob['contentUrl'], 'r', ['X-Drive-Token' => (string)$replayedBlob['workingCopyToken']])->getStatusCode());
    }

    // 9. K16 knows the working copies

    public function testAStagedBlobIsInUse(): void
    {
        $space = $this->createSpace('agentSpace:10', ['agentDrive:account:10']);
        $claims = static::writerClaims('account:10', ['agentDrive:account:10'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 's.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'contentType' => 'text/plain']]], $claims, 'stage'));
        $driveBlobId = (int)static::elements($staged['stagedUploads'])[0]['stagedBlob']['driveBlobId'];
        $purge = $this->callApi('DELETE', '/api/drive/system/blobs/' . $driveBlobId, null, static::systemClaims(), 'k16');
        $this->assertSame(409, $purge->getStatusCode(), (string)$purge->getContent());
        $this->assertSame('BLOB_IN_USE', static::json($purge)['reasonCode'] ?? null);
    }

    // 10. unknown routes and methods answer JSON

    public function testUnknownRoutesAndMethodsAnswerJson(): void
    {
        foreach (['/drive-content/workingCopies/nonsense', '/api/drive/nonsense', '/nonsense'] as $path) {
            $response = $this->callBytes('GET', $path);
            $this->assertSame(404, $response->getStatusCode(), $path . ': ' . substr((string)$response->getContent(), 0, 200));
            $this->assertStringContainsString('application/json', (string)$response->headers->get('Content-Type'));
            $this->assertArrayHasKey('error', static::json($response));
        }
        $wrongMethod = $this->callBytes('POST', '/drive-content/workingCopies/blobs/1', 'x');
        $this->assertSame(405, $wrongMethod->getStatusCode(), substr((string)$wrongMethod->getContent(), 0, 200));
        $this->assertStringContainsString('GET', (string)$wrongMethod->headers->get('Allow'));
        $this->assertArrayHasKey('error', static::json($wrongMethod));
        $apiWrongMethod = $this->callApi('DELETE', '/api/drive/settings', null, static::systemClaims());
        $this->assertSame(405, $apiWrongMethod->getStatusCode());
        $this->assertArrayHasKey('error', static::json($apiWrongMethod));
        $healthWrongMethod = $this->callBytes('DELETE', '/healthz');
        $this->assertSame(405, $healthWrongMethod->getStatusCode(), substr((string)$healthWrongMethod->getContent(), 0, 200));
        $this->assertStringContainsString('application/json', (string)$healthWrongMethod->headers->get('Content-Type'));
        $this->assertArrayHasKey('error', static::json($healthWrongMethod));
    }

    protected static function runAsSystem(callable $work): mixed
    {
        return DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), $work);
    }

    protected static function findBlobIdOfNode(int $driveNodeId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
    }

    protected static function findStorageKeyOfNode(int $driveNodeId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "storageKey" FROM "DriveBlobs" WHERE "id" = ?', [static::findBlobIdOfNode($driveNodeId)]);
    }

    protected static function findBlobState(int $driveBlobId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
    }

    protected static function createSecondConnection(): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $_ENV['DB_DEFAULT_CONNECTION_HOST'],
            'port' => (int)$_ENV['DB_DEFAULT_CONNECTION_HOST_PORT'],
            'dbname' => $_ENV['DB_DEFAULT_CONNECTION_DB_NAME'],
            'user' => $_ENV['DB_DEFAULT_CONNECTION_USER'],
            'password' => $_ENV['DB_DEFAULT_CONNECTION_PASSWORD'],
        ]);
    }

    protected static function getBlobsService(): DriveBlobsService
    {
        return DDDService::instance()->getService(DriveBlobsService::class);
    }

    protected static function getMaintenanceService(): DriveMaintenanceService
    {
        return DDDService::instance()->getService(DriveMaintenanceService::class);
    }

    protected static function getSpacesService(): DriveSpacesService
    {
        return DDDService::instance()->getService(DriveSpacesService::class);
    }

    protected static function getOperationsService(): DriveOperationsService
    {
        return DDDService::instance()->getService(DriveOperationsService::class);
    }

    protected static function getAfterCommitService(): DriveAfterCommitService
    {
        return DDDService::instance()->getService(DriveAfterCommitService::class);
    }
}

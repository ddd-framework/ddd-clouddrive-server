<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveReconcileService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Tests\CloudDriveServer\Support\EveryBlobProgressDriveReconcileService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Symfony\Component\Console\Output\BufferedOutput;

/** app:drive:maintain additions (operation keys, contexts, stale transfers) and app:drive:reconcile */
class MaintenanceAndReconcileTest extends ServerApiTestCase
{
    public function testMaintenanceDeletesExpiredKeysAndContexts(): void
    {
        $this->createSpace('library', ['library']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveOperations" SET "expiresAt" = NOW() - INTERVAL \'1 day\'');
        $this->callApi('POST', '/api/drive/contexts', ['context' => static::signContext('GET', '/api/drive/spaces/list', static::systemClaims())]);
        $connection->executeStatement('UPDATE "DriveCallContexts" SET "expiresAt" = NOW() - INTERVAL \'1 hour\'');
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        $resultLines = $driveMaintenanceService->deleteExpiredOperationsAndContexts(false);
        $this->assertSame(['operation keys: 1 past their retention deleted', 'registered call contexts: 1 expired deleted'], $resultLines);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveOperations"'));
    }

    public function testReconcileFindsBlobsWithoutTheirObject(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $node = $this->uploadFile((int)$space['id'], 'lost.txt', 'lost bytes', $claims)['driveNode'];
        $this->uploadFile((int)$space['id'], 'kept.txt', 'kept bytes', $claims);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $storageKey = (string)$connection->fetchOne('SELECT b."storageKey" FROM "DriveBlobs" b JOIN "DriveFileVersions" v ON v."driveBlobId" = b."id" WHERE v."driveNodeId" = ?', [(int)$node['id']]);
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $driveBlobsService->getObjectStorage()->deleteObject($storageKey);
        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        $report = $driveReconcileService->reconcileBlobObjects(false);
        $this->assertCount(2, $report);
        $this->assertStringContainsString('nodes [' . $node['id'] . ']', $report[0]);
        $this->assertStringContainsString('2 blobs checked, 1 without their object', $report[1]);

        // a progress line while it runs: checked of total, findings so far, bytes read
        $progressOutput = new BufferedOutput();
        $verifiedLines = (new EveryBlobProgressDriveReconcileService())->reconcileBlobObjects(false, 100000, true, $progressOutput);
        $this->assertSame($report, array_map(static fn(string $line) => str_replace(', 0 with other content (size, sha256 compared)', '', $line), $verifiedLines));
        $progressLines = explode("\n", trim($progressOutput->fetch()));
        $this->assertCount(2, $progressLines);
        $this->assertMatchesRegularExpression('/^progress: 1 of 2 blobs checked, [01] without their object, 0 with other content, [0-9.]+ [KMG]?B read, /', $progressLines[0]);
        $this->assertStringStartsWith('progress: 2 of 2 blobs checked, 1 without their object, 0 with other content, 10 B read, ', $progressLines[1]);

        $driveReconcileService->reconcileBlobObjects(true);
        $this->assertSame('STORE_OBJECT_MISSING', $connection->fetchOne('SELECT "stateReasonCode" FROM "DriveBlobs" WHERE "storageKey" = ?', [$storageKey]));
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims)->getStatusCode(), 'a lost object reads as not found');
    }

    public function testStorePrefixConfinesObjectsAndSweeps(): void
    {
        $storeRoot = (string)getenv('PLATFORM_STORAGE_CLOUDDRIVE_DIR') ?: (string)($_ENV['PLATFORM_STORAGE_CLOUDDRIVE_DIR'] ?? '');
        $foreignStore = new FilesystemObjectStorage($storeRoot, 'ws-b/');
        $foreignStore->putObject('1/2026/1-foreign', 'not ours');
        $foreignUploadId = $foreignStore->createMultipartUpload('pending/foreign');
        touch($storeRoot . '/ws-b/' . FilesystemObjectStorage::MULTIPART_DIRECTORY . '/' . $foreignUploadId, time() - 7 * 86400);

        $space = $this->createSpace('library', ['library']);
        $node = $this->uploadFile((int)$space['id'], 'mine.txt', 'mine', static::writerClaims('account:1', ['library'], ['WRITE']))['driveNode'];
        $storageKey = (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT b."storageKey" FROM "DriveBlobs" b JOIN "DriveFileVersions" v ON v."driveBlobId" = b."id" WHERE v."driveNodeId" = ?', [(int)$node['id']]);
        $this->assertFileExists($storeRoot . '/' . ServerTestEnvironment::STORE_PREFIX . '/' . $storageKey, 'the drive writes below its prefix');
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $ownUploadId = $driveBlobsService->getObjectStorage()->createMultipartUpload('pending/own');
        touch($storeRoot . '/' . ServerTestEnvironment::STORE_PREFIX . '/' . FilesystemObjectStorage::MULTIPART_DIRECTORY . '/' . $ownUploadId, time() - 7 * 86400);

        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        $driveMaintenanceService->runMaintenance(false);
        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        $this->assertStringContainsString('0 without their object', (string)array_reverse($driveReconcileService->reconcileBlobObjects(true))[0]);

        $this->assertSame([], array_map(static fn($upload) => $upload->uploadId, $driveBlobsService->getObjectStorage()->listMultipartUploads()->getElements()), 'the own stale upload is aborted');
        $this->assertSame([$foreignUploadId], array_map(static fn($upload) => $upload->uploadId, $foreignStore->listMultipartUploads()->getElements()), 'another prefix is never touched');
        $this->assertSame('not ours', $foreignStore->getObjectContent('1/2026/1-foreign'));
        $this->assertSame('mine', $driveBlobsService->getObjectStorage()->getObjectContent($storageKey));
    }
}

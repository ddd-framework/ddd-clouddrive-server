<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestWithoutScanStamp;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Tests\CloudDriveServer\Support\CappedReadDriveBlobsService;
use DDD\Tests\CloudDriveServer\Support\FailingIngestDriveBlobsService;
use DDD\Tests\CloudDriveServer\Support\ServiceOverrideDriveIngestBlobHandler;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use DDD\Tests\CloudDriveServer\Support\RecordingDriveMalwareScannersService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveScanResult;

/**
 * R-D8 (review finding): in multi-tenant mode every path that scans hands the scan to an ingest consumer of the tenant
 * — an upload that asks to wait for its scan, the system ingest of an EXTERNAL blob (K11), a rescan — and the scanner
 * refuses any process that is not an ingest consumer, a console command included.
 */
class TenantScansOnlyInConsumersTest extends MultiTenantApiTestCase
{
    public function testAnUploadWaitingForItsScanIsStillQueued(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-wait');
        $claims = static::systemClaims();
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/spaces/' . (int)$driveSpace['id'] . '/uploads', ['sizeBytes' => 4, 'contentType' => 'text/plain', 'fileName' => 'w.txt'], $claims, 'reserve-w'))['reservation'];
        $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'wait', ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
        $complete = $this->callAs('tenant-a', 'POST', '/api/drive/uploads/' . (int)$reservation['driveBlobId'] . '/complete', ['name' => 'w.txt', 'scanWaitSeconds' => 30], $claims, 'complete-w');
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'the scan waits for a consumer, not in the request');
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findBlobStateOfTenant('tenant-a', (int)$reservation['driveBlobId']));

        $consumer = $this->runConsumer('drive_ingest', 1);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', (int)$reservation['driveBlobId']));
    }

    public function testTheSystemIngestOfAnExternalBlobIsAJob(): void
    {
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode('external:drive:1'), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-ext');
        $this->assertSame(200, $external->getStatusCode(), (string)$external->getContent());
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'ext.txt'], static::systemClaims(), 'k9'))['reservation'];
        $this->assertSame(200, $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'ext', ['X-Drive-Token' => (string)$reservation['uploadToken']])->getStatusCode());

        $ingested = $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . (int)$reservation['driveBlobId'] . '/ingest', ['fileName' => 'ext.txt', 'scanWaitSeconds' => 30], static::systemClaims(), 'k11');
        $this->assertSame(200, $ingested->getStatusCode(), (string)$ingested->getContent());
        $this->assertSame(DriveBlob::STATE_PENDING, static::json($ingested)['driveBlob']['state'], 'not scanned in the request');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'));
        $this->assertSame(0, $this->countQueuedRowsOfTenant('tenant-b', 'drive_ingest'));

        $consumer = $this->runConsumer('drive_ingest', 1);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', (int)$reservation['driveBlobId']));
    }

    public function testTheSystemIngestOfAnExternalBlobWithoutTheScanIsAJobThatRecordsNoScan(): void
    {
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode('external:drive:2'), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-ext-unscanned');
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => 4, 'contentType' => 'text/plain', 'fileName' => 'view.txt'], static::systemClaims(), 'k9-unscanned'))['reservation'];
        $this->assertSame(200, $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'view', ['X-Drive-Token' => (string)$reservation['uploadToken']])->getStatusCode());

        $ingested = $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . (int)$reservation['driveBlobId'] . '/ingest', ['fileName' => 'view.txt', 'isScanned' => false], static::systemClaims(), 'k11-unscanned');
        $this->assertSame(200, $ingested->getStatusCode(), (string)$ingested->getContent());
        $this->assertSame(DriveBlob::STATE_PENDING, static::json($ingested)['driveBlob']['state'], 'the type policy reads the bytes in a consumer too');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'));
        $queuedHeaders = (string)$this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT headers FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            ['drive_ingest']
        ));
        $this->assertStringContainsString(DriveIngestWithoutScanStamp::class, stripslashes($queuedHeaders), 'the job carries K11\'s isScanned as its stamp');

        $consumer = $this->runConsumer('drive_ingest', 1);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', (int)$reservation['driveBlobId']));
    }

    public function testTheScannerRefusesEveryProcessButAnIngestConsumer(): void
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        $filePath = (string)tempnam(sys_get_temp_dir(), 'scan-');
        file_put_contents($filePath, 'x');
        try {
            $driveMalwareScannersService->markConsumedTransports([]);
            $this->assertSame(DriveMalwareScannersService::SCAN_OUTSIDE_CONSUMER_DETAIL, $driveMalwareScannersService->scanFile($filePath)->detail, 'a console command (CLI) does not scan');
            $driveMalwareScannersService->markConsumedTransports(['drive_render']);
            $this->assertSame(DriveMalwareScannersService::SCAN_OUTSIDE_CONSUMER_DETAIL, $driveMalwareScannersService->scanFile($filePath)->detail, 'nor a consumer of another queue');
            $driveMalwareScannersService->markConsumedTransports(['drive_ingest']);
            $this->assertNotSame(DriveMalwareScannersService::SCAN_OUTSIDE_CONSUMER_DETAIL, $driveMalwareScannersService->scanFile($filePath)->detail);
        } finally {
            $driveMalwareScannersService->markConsumedTransports([]);
            unlink($filePath);
        }
    }

    public function testTheScannersWordsGoToThePlatformLogNotTheTenant(): void
    {
        $recordingDriveMalwareScannersService = new RecordingDriveMalwareScannersService();
        $storedDetail = $this->runInTenant('tenant-a', static fn (): ?string => $recordingDriveMalwareScannersService->buildStoredScanDetail(
            DriveScanResult::create(DriveScanResult::OUTCOME_INFECTED, 'stream: Win.Test.EICAR_HDB-1 FOUND')
        ));
        $this->assertSame('blocked by the malware scan', $storedDetail, 'the tenant gets the outcome only');
        $this->assertSame(['tenant-a: stream: Win.Test.EICAR_HDB-1 FOUND'], $recordingDriveMalwareScannersService->platformLogLines, 'the signature name is in the platform\'s log, with the tenant');
    }

    public function testNoWebProcessDownloadsATenantsBytesForAnIngest(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-guard');
        $upload = $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'g.txt', 'guarded');
        $driveBlobId = (int)$this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT MAX("id") FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '"'
        ));
        $this->expectException(DriveTenantIsolationException::class);
        $this->runInTenant('tenant-a', static function () use ($driveBlobId): void {
            /** @var DriveBlobsService $driveBlobsService */
            $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                $driveBlobsService->ingestBlob($driveBlobsService->find($driveBlobId, false), false);
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
        });
    }

    public function testTheIngestsReadOfAnObjectStopsAtTheCheckedSize(): void
    {
        $cappedReadDriveBlobsService = new CappedReadDriveBlobsService();
        $writtenBytes = $this->runInTenant('tenant-a', static function () use ($cappedReadDriveBlobsService): int {
            $cappedReadDriveBlobsService->getObjectStorage()->putObject('test/grown-object', str_repeat('x', 4096), 'application/octet-stream');
            $filePath = (string)DriveTenantContextService::instance()->createTemporaryFile('capped-');
            $cappedReadDriveBlobsService->saveObjectToFileUpToForTest('test/grown-object', $filePath, 10);
            $writtenBytes = (int)filesize($filePath);
            unlink($filePath);
            return $writtenBytes;
        });
        $this->assertSame(11, $writtenBytes, 'the checked size and one byte to see that it grew, never the whole object');
    }

    public function testAVersionlessBlobWhoseScanFailedIsQueuedAgainOnce(): void
    {
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode('external:drive:2'), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-ext-2');
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'ext.txt'], static::systemClaims(), 'k9-2'))['reservation'];
        $driveBlobId = (int)$reservation['driveBlobId'];
        $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'ext', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11-a');
        $this->runConsumer('drive_ingest', 1);
        // its scan could not run (scanner away): handled, SCAN_FAILED, no version that maintenance could requeue
        $this->markScanFailedOfTenant('tenant-a', $driveBlobId);

        // review finding: the failed scan's completion and K11's new dispatch fall into one stored second (whole
        // seconds; the completion stamped at or after the dispatch's second): the completion must not read as the new job's
        $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" SET "ingestHandledAt" = now() + interval \'5 seconds\' WHERE "id" = ?',
            [$driveBlobId]
        ));
        $retried = $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11-b');
        $this->assertSame(200, $retried->getStatusCode(), (string)$retried->getContent());
        $this->assertSame(DriveBlob::STATE_SCAN_FAILED, static::json($retried)['driveBlob']['state'], 'the state it has, the scan queued');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'K11 queues the scan again');
        $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11-c');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'once while one waits (the dispatch cleared the earlier completion)');
        $this->runConsumer('drive_ingest', 1);
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', $driveBlobId));

        // the maintenance does the same for one nobody asks for again
        $this->markScanFailedOfTenant('tenant-a', $driveBlobId);
        $maintenanceLines = $this->runInTenant('tenant-a', static function (): array {
            /** @var DriveMaintenanceService $driveMaintenanceService */
            $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                return [...$driveMaintenanceService->rescanFailedScans(false), ...$driveMaintenanceService->rescanFailedScans(false)];
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
        });
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), implode("\n", $maintenanceLines));
        $this->runConsumer('drive_ingest', 1);
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', $driveBlobId));
    }

    public function testALateMessageOfAReplacedDispatchDoesNotCompleteTheNewOne(): void
    {
        // review finding: a completion was stamped by blob id alone, so a message lost past ingestLostMessageHours that
        // ran after its replacement was dispatched marked the replacement handled, and another one could be queued
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode('external:drive:4'), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-ext-4');
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'ext.txt'], static::systemClaims(), 'k9-4'))['reservation'];
        $driveBlobId = (int)$reservation['driveBlobId'];
        $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'ext', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        // a dispatch 7 hours ago whose message never came back: lost
        $lostDispatchedAt = (string)$this->runInTenant('tenant-a', static function () use ($driveBlobId): ?string {
            EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'UPDATE "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" SET "ingestDispatchedAt" = date_trunc(\'second\', now()) - interval \'7 hours\', "ingestHandledAt" = NULL WHERE "id" = ?',
                [$driveBlobId]
            );
            return DDDService::instance()->getService(DriveBlobsService::class)->findIngestDispatchedAt($driveBlobId);
        });
        $this->assertSame(200, $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11-lost-1')->getStatusCode());
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'the replacement is queued');
        $blobsServiceCall = fn (callable $work): mixed => $this->runInTenant('tenant-a', static fn (): mixed => $work(DDDService::instance()->getService(DriveBlobsService::class)));
        $this->assertFalse($blobsServiceCall(static fn (DriveBlobsService $driveBlobsService): bool => $driveBlobsService->markIngestHandled($driveBlobId, $lostDispatchedAt)), 'the lost message, run late, completes only its own dispatch');
        $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11-lost-2');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'the replacement still waits: no third message');
        $this->runConsumer('drive_ingest', 1);
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->findBlobStateOfTenant('tenant-a', $driveBlobId), 'the replacement completes it');
    }

    public function testK11WaitsUpToScanWaitSecondsForItsCommittedJob(): void
    {
        // K11 with scanWaitSeconds: the dispatch is committed first, the call waits for the consumer's scan
        $driveBlobId = $this->reserveAndUploadExternalBlob('external:drive:4', 'k9-4', 'wait.txt', 'wai');
        $consumerProcess = $this->startConsumer('drive_ingest', 1, 30);
        try {
            $waited = $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'wait.txt', 'scanWaitSeconds' => 10], static::systemClaims(), 'k11-wait');
        } finally {
            $consumerProcess->wait();
        }
        $this->assertSame(200, $waited->getStatusCode(), (string)$waited->getContent());
        $this->assertSame(DriveBlob::STATE_RELEASED, static::json($waited)['driveBlob']['state'], 'the state the job reached within the wait');

        // nobody consumes: the wait ends at min(scanWaitSeconds, 10 s) with the state reached
        $waitingBlobId = $this->reserveAndUploadExternalBlob('external:drive:5', 'k9-5', 'nobody.txt', 'nob');
        $startedAt = microtime(true);
        $unconsumed = $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $waitingBlobId . '/ingest', ['fileName' => 'nobody.txt', 'scanWaitSeconds' => 60], static::systemClaims(), 'k11-nobody');
        $waitedSeconds = microtime(true) - $startedAt;
        $this->assertSame(DriveBlob::STATE_PENDING, static::json($unconsumed)['driveBlob']['state']);
        $this->assertGreaterThanOrEqual(DriveBlobsService::MAX_SCAN_WAIT_SECONDS - 1, $waitedSeconds, 'it waited');
        $this->assertLessThan(DriveBlobsService::MAX_SCAN_WAIT_SECONDS + 5, $waitedSeconds, 'never past 10 s');
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'), 'the job is committed and waits');
    }

    public function testAnUploadCompletionWaitsUpToScanWaitSecondsForItsCommittedJob(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-scan-wait');
        $consumerProcess = $this->startConsumer('drive_ingest', 1, 30);
        try {
            $completed = $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'waited.txt', 'waited', 10);
        } finally {
            $consumerProcess->wait();
        }
        $this->assertNotNull($completed['driveNode']['latestVersionId'] ?? null);
        $this->assertSame($completed['driveNode']['latestVersionId'], $completed['driveNode']['currentVersionId'] ?? null, 'the answer shows the version released by the consumer within the wait');
    }

    public function testAnUploadCompletionCutOffWhileItWaitsIsReplayedNotWrittenAgain(): void
    {
        // review finding: the write was committed before its operation's result: a process that died (or a poll that
        // failed) while it waited released the key or left it RUNNING, and the retry wrote again or was refused
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-scan-cut');
        $claims = static::systemClaims();
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/spaces/' . (int)$driveSpace['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'cut.txt'], $claims, 'reserve-cut'))['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'cut', ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
        }
        $completePath = '/api/drive/uploads/' . (int)$reservation['driveBlobId'] . '/complete';
        $completeBody = ['name' => 'cut.txt', 'scanWaitSeconds' => 10];
        [$webProcess, $baseUrl] = $this->startWebProcess();
        try {
            // no consumer: the call waits its 10 s; it is cut off in the middle of the wait
            $callProcess = $this->startCallAsThroughWebProcess($baseUrl, 'tenant-a', 'POST', $completePath, $completeBody, $claims, 'complete-cut');
            $callProcess->start();
            $operationState = null;
            $startedAt = microtime(true);
            while (microtime(true) - $startedAt < 8 && $operationState !== 'DONE') {
                usleep(200000);
                $operationState = $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                    'SELECT "state" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Operations\DBDriveOperationModel::getTableName() . '" WHERE "operationKey" = ?',
                    ['complete-cut']
                ));
            }
            $this->assertSame('DONE', $operationState, 'the result is stored with the write, before the wait');
            $webProcess->signal(9);
            $callProcess->stop(0);
        } finally {
            $webProcess->stop(0);
        }
        $retried = $this->callAs('tenant-a', 'POST', $completePath, $completeBody, $claims, 'complete-cut');
        $this->assertSame(200, $retried->getStatusCode(), (string)$retried->getContent());
        $versionCount = (int)$this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel::getTableName() . '" WHERE "driveNodeId" = ?',
            [(int)static::json($retried)['driveNode']['id']]
        ));
        $this->assertSame(1, $versionCount, 'replayed: one version, not a second write');
        $this->assertNotTrue(static::json($retried)['isConflict'] ?? null, 'the retry is no conflict with its own first attempt');
    }

    protected function reserveAndUploadExternalBlob(string $spaceKey, string $reservationKey, string $fileName, string $content): int
    {
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode($spaceKey), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-' . $reservationKey);
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => strlen($content), 'contentType' => 'text/plain', 'fileName' => $fileName], static::systemClaims(), $reservationKey))['reservation'];
        $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        return (int)$reservation['driveBlobId'];
    }

    public function testAVersionlessIngestThatFailsOnTheWayLeavesTheBlobToTheMaintenance(): void
    {
        // review finding: a read cut short (or a scratch write) was swallowed and stamped handled: PENDING, no job
        $external = $this->callAs('tenant-a', 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode('external:drive:3'), ['spaceKind' => 'externalDrive', 'audience' => 'INTERNAL', 'title' => 'External', 'scopeKeys' => []], static::systemClaims(), 'create-ext-3');
        $externalSpaceId = (int)static::json($external)['driveSpace']['id'];
        $reservation = static::json($this->callAs('tenant-a', 'POST', '/api/drive/system/spaces/' . $externalSpaceId . '/blobs', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'cut.txt'], static::systemClaims(), 'k9-3'))['reservation'];
        $driveBlobId = (int)$reservation['driveBlobId'];
        $this->callBytesAs('tenant-a', 'PUT', '/drive-content/uploads/content', 'cut', ['X-Drive-Token' => (string)$reservation['uploadToken']]);
        $this->callAs('tenant-a', 'POST', '/api/drive/system/blobs/' . $driveBlobId . '/ingest', ['fileName' => 'cut.txt'], static::systemClaims(), 'k11-cut');
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findBlobStateOfTenant('tenant-a', $driveBlobId));

        $failingIngestDriveBlobsService = new FailingIngestDriveBlobsService();
        $serviceOverrideDriveIngestBlobHandler = new ServiceOverrideDriveIngestBlobHandler();
        $serviceOverrideDriveIngestBlobHandler->driveBlobsServiceOverride = $failingIngestDriveBlobsService;
        // the retry state cannot be written either: the job fails, Messenger retries it, nothing is stamped
        $failingIngestDriveBlobsService->isRetryStateUnwritable = true;
        $isRethrown = false;
        try {
            $this->runInTenant('tenant-a', static fn () => $serviceOverrideDriveIngestBlobHandler(new DriveIngestBlobMessage($driveBlobId, 'cut.txt')));
        } catch (\Throwable) {
            $isRethrown = true;
        }
        $this->assertTrue($isRethrown, 'thrown for Messenger\'s retry');
        $this->assertSame([DriveBlob::STATE_PENDING, null], $this->findStateAndHandledStampOfTenant('tenant-a', $driveBlobId), 'still pending, the job still waits');

        $failingIngestDriveBlobsService->isRetryStateUnwritable = false;
        $this->runInTenant('tenant-a', static fn () => $serviceOverrideDriveIngestBlobHandler(new DriveIngestBlobMessage($driveBlobId, 'cut.txt')));
        [$state, $handledAt] = $this->findStateAndHandledStampOfTenant('tenant-a', $driveBlobId);
        $this->assertSame(DriveBlob::STATE_SCAN_FAILED, $state, 'a state the failed-scan maintenance sends again');
        $this->assertNotNull($handledAt, 'the job is done');
        $sentAgain = $this->runInTenant('tenant-a', static function () use ($driveBlobId): array {
            /** @var DriveBlobsService $driveBlobsService */
            $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                return $driveBlobsService->findBlobsWithFailedScan(1000)->getEntityIds();
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
        });
        $this->assertContains($driveBlobId, $sentAgain);
    }

    /** @return array{0: ?string, 1: ?string} */
    protected function findStateAndHandledStampOfTenant(string $tenantId, int $driveBlobId): array
    {
        $row = $this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "state", "ingestHandledAt" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" WHERE "id" = ?',
            [$driveBlobId]
        ));
        return [$row['state'] ?? null, $row['ingestHandledAt'] ?? null];
    }

    public function testARescanAnswersTheBlobsStateNotAPendingItDoesNotHave(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-rescan-failed');
        $upload = $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'f.txt', 'scan failed');
        $this->runConsumer('drive_ingest', 1);
        $versionId = (int)($upload['driveNode']['latestVersionId'] ?? $upload['driveNode']['currentVersionId']);
        $driveBlobId = (int)$this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "driveBlobId" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel::getTableName() . '" WHERE "id" = ?',
            [$versionId]
        ));
        $this->markScanFailedOfTenant('tenant-a', $driveBlobId);
        $rescan = $this->callAs('tenant-a', 'POST', '/api/drive/versions/' . $versionId . '/rescan', [], static::systemClaims(), 'rescan-failed');
        $this->assertSame(200, $rescan->getStatusCode(), (string)$rescan->getContent());
        $this->assertSame(['state' => DriveBlob::STATE_SCAN_FAILED, 'isQueued' => true], array_intersect_key(static::json($rescan), ['state' => 1, 'isQueued' => 1]));
        $this->assertSame(1, $this->countQueuedRowsOfTenant('tenant-a', 'drive_ingest'));
    }

    protected function markScanFailedOfTenant(string $tenantId, int $driveBlobId): void
    {
        $this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" SET "state" = ?, "stateReason" = ?, "ingestHandledAt" = now() - interval \'1 minute\', "ingestDispatchedAt" = now() - interval \'2 minutes\' WHERE "id" = ?', // stamps keep whole seconds
            [DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . ': the scanner was away', $driveBlobId]
        ));
    }

    protected function countQueuedRowsOfTenant(string $tenantId, string $queueName): int
    {
        return (int)$this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            [$queueName]
        ));
    }

    protected function findBlobStateOfTenant(string $tenantId, int $driveBlobId): ?string
    {
        $state = $this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "state" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" WHERE "id" = ?',
            [$driveBlobId]
        ));
        return $state === false ? null : (string)$state;
    }
}

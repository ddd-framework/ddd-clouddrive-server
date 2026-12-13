<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * Previews of pictures (docs/api.md 4.11, docs/operations.md › Previews): a released picture gets PENDING derivatives
 * and a `drive_render` job; the job makes the WebP pictures; the list items carry their state and kinds; E3 with
 * `derivative` delivers them cacheable for the host's window; a trashed file answers 404; a file the decoder refuses is
 * FAILED and never tried again; the maintenance backfills older pictures; the purge deletes objects and rows; a
 * database without the table works as before. A PDF gets the same kinds from its first page (pdftoppm); an encrypted or
 * broken PDF is FAILED; a PDF over `derivatives.maxPdfSourceBytes` is skipped.
 */
class BlobDerivativesTest extends ServerApiTestCase
{
    public function testAReleasedPictureGetsItsPreviewsAndTheyAreDelivered(): void
    {
        $space = $this->createSpace('previews', ['previews']);
        $claims = static::writerClaims('account:3', ['previews']);
        $node = $this->uploadFile((int)$space['id'], 'photo.png', DrivePictureFixtures::buildPng(1200, 800), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);

        $this->assertSame(['PREVIEW' => 'PENDING', 'THUMBNAIL' => 'PENDING', 'TILE' => 'PENDING'], $this->findDerivativeStates($driveBlobId));
        $this->assertSame(1, $this->countQueuedMessages('drive_render'), 'one job of drive_render');
        $item = $this->findListItem((int)$space['id'], 'photo.png', $claims);
        $this->assertSame('PENDING', $item['previewState'] ?? null);
        $this->assertSame([], $item['previewKinds'] ?? null);

        $this->deriveBlob($driveBlobId);
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['READY', 'READY', 'READY'], array_column($rows, 'state'));
        $this->assertSame([1200, 800], [(int)$rows['PREVIEW']['width'], (int)$rows['PREVIEW']['height']], 'never enlarged');
        $this->assertSame([960, 640], [(int)$rows['TILE']['width'], (int)$rows['TILE']['height']]);
        $this->assertSame([320, 213], [(int)$rows['THUMBNAIL']['width'], (int)$rows['THUMBNAIL']['height']]);
        $this->assertStringStartsWith('data:image/webp;base64,', (string)$rows['THUMBNAIL']['placeholder']);
        $this->assertNull($rows['TILE']['placeholder']);

        $item = $this->findListItem((int)$space['id'], 'photo.png', $claims);
        $this->assertSame('READY', $item['previewState'] ?? null);
        $this->assertSame(['THUMBNAIL', 'TILE', 'PREVIEW'], $item['previewKinds'] ?? null);
        $this->assertSame((int)$node['currentVersionId'], $item['previewVersionId'] ?? null);
        $this->assertSame([1200, 800], [$item['previewWidth'] ?? null, $item['previewHeight'] ?? null]);
        $card = static::elements(static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $node['id']]], $claims))['cards'])[0] ?? [];
        $this->assertSame('READY', $card['previewState'] ?? null, 'a file card carries the previews like a list item');
        $this->assertSame(['THUMBNAIL', 'TILE', 'PREVIEW'], $card['previewKinds'] ?? null);
        $this->assertSame((int)$node['currentVersionId'], $card['previewVersionId'] ?? null);

        $cacheUntil = time() + 1800;
        $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'versionId' => $node['currentVersionId'], 'derivative' => 'THUMBNAIL', 'cacheUntil' => $cacheUntil], $claims));
        $stream = $this->callBytes('GET', $delivery['url']);
        $this->assertSame(200, $stream->getStatusCode());
        $this->assertSame('image/webp', $stream->headers->get('Content-Type'));
        $webpBytes = static::body($stream);
        $this->assertSame(['RIFF', 'WEBP'], [substr($webpBytes, 0, 4), substr($webpBytes, 8, 4)]);
        $cacheControl = (string)$stream->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('immutable', $cacheControl);
        $this->assertMatchesRegularExpression('/max-age=(\d+)/', $cacheControl);
        preg_match('/max-age=(\d+)/', $cacheControl, $maxAgeMatches);
        $this->assertEqualsWithDelta(1800, (int)$maxAgeMatches[1], 10, 'the browser keeps it until the window ends');
        $etag = (string)$stream->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->callBytes('GET', $delivery['url'], null, ['If-None-Match' => $etag])->getStatusCode());

        // a window further ahead than urlWindowSeconds is cut to it
        $farDelivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'TILE', 'cacheUntil' => time() + 86400], $claims));
        preg_match('/max-age=(\d+)/', (string)$this->callBytes('GET', $farDelivery['url'])->headers->get('Cache-Control'), $farMatches);
        $this->assertLessThanOrEqual(3600, (int)($farMatches[1] ?? 0));

        // E3 checks the reader, the kind, and the trash
        $this->assertSame(404, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'THUMBNAIL'], static::userClaims('account:8'))->getStatusCode());
        $this->assertSame(400, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'POSTER'], $claims)->getStatusCode());
        $this->callApi('POST', '/api/drive/nodes/' . $node['id'] . '/trash', null, $claims, 'trash-photo');
        $this->assertSame(404, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'THUMBNAIL'], $claims)->getStatusCode(), 'a trashed file has no preview');
        $this->assertSame(404, $this->callBytes('GET', $delivery['url'])->getStatusCode(), 'its preview URL answers 404');

        // the purge of the blob deletes the objects and the rows
        $driveBlobsService = $this->getDriveBlobsService();
        $driveBlob = $driveBlobsService->find($driveBlobId, false);
        $storageKeys = DriveBlobDerivativesService::buildStorageKeysOfBlob((string)$driveBlob->storageKey);
        $this->assertTrue($driveBlobsService->getObjectStorage()->objectExists($storageKeys[0]));
        $driveBlobsService->deleteDerivedObjects($driveBlob);
        foreach ($storageKeys as $storageKey) {
            $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists($storageKey));
        }
        $this->assertSame([], $this->findDerivativeStates($driveBlobId));
    }

    public function testAPictureTheDecoderRefusesIsFailedAndNeverTriedAgain(): void
    {
        $space = $this->createSpace('broken', ['broken']);
        $claims = static::writerClaims('account:3', ['broken']);
        // a PNG cut after its header: typed as a picture, not decodable
        $node = $this->uploadFile((int)$space['id'], 'broken.png', substr(DrivePictureFixtures::buildPng(400, 300), 0, 60), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->assertCount(3, $this->findDerivativeStates($driveBlobId));

        $this->deriveBlob($driveBlobId);
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($rows, 'state'));
        $this->assertSame(DriveBlobDerivative::FAILURE_UNDECODABLE, $rows['THUMBNAIL']['failureReasonCode']);
        $this->assertSame(1, (int)$rows['THUMBNAIL']['attempts']);

        // neither the job nor the maintenance touches a FAILED derivative again
        $this->deriveBlob($driveBlobId);
        $this->runDerivativesMaintenance();
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($rows, 'state'));
        $this->assertSame(1, (int)$rows['THUMBNAIL']['attempts']);
        $this->assertSame('FAILED', $this->findListItem((int)$space['id'], 'broken.png', $claims)['previewState'] ?? null);
    }

    public function testAPixelBombJpegIsFailedFromItsHeaderNeverDecoded(): void
    {
        $space = $this->createSpace('bomb', ['bomb']);
        $claims = static::writerClaims('account:3', ['bomb']);
        // 240 megapixels claimed by a few hundred bytes, above even the JPEG cap (maxJpegSourcePixels 200 M)
        $node = $this->uploadFile((int)$space['id'], 'bomb.jpg', DrivePictureFixtures::buildJpegClaimingSize(16000, 15000), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->deriveBlob($driveBlobId);
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($rows, 'state'), 'FAILED with a reason, not a death');
        $this->assertSame(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, $rows['PREVIEW']['failureReasonCode']);
        $this->assertStringContainsString('16000 x 15000 pixels', (string)$rows['PREVIEW']['failureDetail']);
    }

    public function testALargeJpegIsDecodedShrunkOnLoadAndGetsItsPreviews(): void
    {
        $space = $this->createSpace('large-jpeg', ['large-jpeg']);
        $claims = static::writerClaims('account:3', ['large-jpeg']);
        $node = $this->uploadFile((int)$space['id'], 'large.jpg', DrivePictureFixtures::buildJpeg(5000, 3750), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->deriveBlob($driveBlobId);
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['READY', 'READY', 'READY'], array_column($rows, 'state'));
        $this->assertGreaterThanOrEqual(1800, (int)$rows['PREVIEW']['width'], 'shrunk on load, still a preview of about its edge');
        $this->assertLessThanOrEqual(2048, (int)$rows['PREVIEW']['width']);
        $this->assertSame(320, (int)$rows['THUMBNAIL']['width']);
    }

    public function testAJobTakesOverOnlyRowsADeadProcessLeftAndTheSecondDeathEndsThemFailed(): void
    {
        $space = $this->createSpace('deaths', ['deaths']);
        $claims = static::writerClaims('account:3', ['deaths']);
        $retriedBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'retried.png', DrivePictureFixtures::buildPng(400, 300), $claims)['driveNode']['currentVersionId']);
        $liveBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'live.png', DrivePictureFixtures::buildPng(402, 300), $claims)['driveNode']['currentVersionId']);
        $poisonBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'poison.png', DrivePictureFixtures::buildPng(401, 300), $claims)['driveNode']['currentVersionId']);
        $staleSeconds = DriveBlobDerivativesService::RUNNING_STALE_SECONDS + 60;

        // a job's first delivery claimed the rows and its consumer died: its redelivery (an hour later) takes them over
        $this->leaveRowsRunning($retriedBlobId, 1, $staleSeconds);
        $this->deriveBlob($retriedBlobId);
        $rows = $this->findDerivativeRows($retriedBlobId);
        $this->assertSame(['READY', 'READY', 'READY'], array_column($rows, 'state'), 'one death: taken over and made');
        $this->assertSame(2, (int)$rows['THUMBNAIL']['attempts']);
        $this->assertNull($rows['THUMBNAIL']['failureDetail'], 'the death mark is gone with the result');

        // a live job holds the rows (claimed a moment ago): a late redelivery of another job of the blob leaves them
        $this->leaveRowsRunning($liveBlobId, 1, 30);
        $this->deriveBlob($liveBlobId);
        $liveRows = $this->findDerivativeRows($liveBlobId);
        $this->assertSame(['RUNNING', 'RUNNING', 'RUNNING'], array_column($liveRows, 'state'), 'never the rows of a live job');
        $this->assertSame([1, null], [(int)$liveRows['TILE']['attempts'], $liveRows['TILE']['failureDetail']]);

        // the picture's process died once before (whichever path saw it) and again now: FAILED, released, no third try
        $this->leaveRowsRunning($poisonBlobId, 2, $staleSeconds, DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX . '1');
        $this->deriveBlob($poisonBlobId);
        $rows = $this->findDerivativeRows($poisonBlobId);
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($rows, 'state'));
        $this->assertSame(DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED, $rows['PREVIEW']['failureReasonCode']);
        $this->assertStringContainsString('died 2 times', (string)$rows['PREVIEW']['failureDetail']);
        $this->assertSame(2, (int)$rows['PREVIEW']['attempts'], 'not tried again');
        $this->runDerivativesMaintenance();
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($poisonBlobId), 'state'), 'the maintenance never sends it again');
        $this->assertSame('FAILED', $this->findListItem((int)$space['id'], 'poison.png', $claims)['previewState'] ?? null);
    }

    public function testTheMaintenanceCountsDeathsNotAttemptsAndLetsTheDeadJobComeBackFirst(): void
    {
        $space = $this->createSpace('stale', ['stale']);
        $claims = static::writerClaims('account:3', ['stale']);
        $onceBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'once.png', DrivePictureFixtures::buildPng(40, 30), $claims)['driveNode']['currentVersionId']);
        $twiceBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'twice.png', DrivePictureFixtures::buildPng(41, 30), $claims)['driveNode']['currentVersionId']);
        $staleSeconds = DriveBlobDerivativesService::RUNNING_STALE_SECONDS + 60;
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);
        // three attempts before (a store error, a row of an older release), one death now: tried again, not FAILED
        $this->leaveRowsRunning($onceBlobId, 3, $staleSeconds);
        $this->leaveRowsRunning($twiceBlobId, 2, $staleSeconds, DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX . '1');
        $this->runDerivativesMaintenance();
        $onceRows = $this->findDerivativeRows($onceBlobId);
        $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($onceRows, 'state'), 'one death: tried again');
        $this->assertSame(1, DriveBlobDerivativesService::countProcessDeathsOfDetail($onceRows['TILE']['failureDetail']));
        $twiceRows = $this->findDerivativeRows($twiceBlobId);
        $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($twiceRows, 'state'), 'the second death: FAILED');
        $this->assertSame(DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED, $twiceRows['TILE']['failureReasonCode']);

        // the dead job's own row comes back first: no new job (a new job's death would count for the quarantine again)
        $connection->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "updated" = NOW() - make_interval(secs => ?) WHERE "driveBlobId" = ?',
            [DriveBlobDerivativesService::DEFAULT_PENDING_RESEND_SECONDS * 2, $onceBlobId]
        );
        $this->runDerivativesMaintenance();
        $this->assertSame(0, $this->countQueuedMessages('drive_render'), 'a died row waits for its job\'s redelivery');
        $connection->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "updated" = NOW() - make_interval(secs => ?) WHERE "driveBlobId" = ?',
            [DriveBlobDerivativesService::PROCESS_DEATH_RESEND_SECONDS + 60, $onceBlobId]
        );
        $this->runDerivativesMaintenance();
        $this->assertSame(1, $this->countQueuedMessages('drive_render'), 'that job is lost: a new one');
        $this->deriveBlob($onceBlobId);
        $this->assertSame(['PREVIEW' => 'READY', 'THUMBNAIL' => 'READY', 'TILE' => 'READY'], $this->findDerivativeStates($onceBlobId));
    }

    public function testTheMaintenanceBackfillsOlderPicturesAndSweepsUnreleasedBlobs(): void
    {
        $space = $this->createSpace('older', ['older']);
        $claims = static::writerClaims('account:3', ['older']);
        $node = $this->uploadFile((int)$space['id'], 'old.png', DrivePictureFixtures::buildPng(40, 30), $claims)['driveNode'];
        $text = $this->uploadFile((int)$space['id'], 'notes.txt', 'no picture', $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        // a picture released before the derivatives existed: no rows, no job
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM "' . DBDriveBlobDerivativeModel::getTableName() . '"');
        $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);

        $this->runDerivativesMaintenance();
        $this->assertSame(['PREVIEW' => 'PENDING', 'THUMBNAIL' => 'PENDING', 'TILE' => 'PENDING'], $this->findDerivativeStates($driveBlobId));
        $this->assertSame([], $this->findDerivativeStates($this->findBlobIdOfVersion((int)$text['currentVersionId'])), 'no picture, no previews');
        $this->assertSame(1, $this->countQueuedMessages('drive_render'));
        $this->deriveBlob($driveBlobId);
        $this->assertSame(['PREVIEW' => 'READY', 'THUMBNAIL' => 'READY', 'TILE' => 'READY'], $this->findDerivativeStates($driveBlobId));

        // a blob that is no longer released loses its previews at the next run
        $connection->executeStatement('UPDATE "DriveBlobs" SET "state" = \'BLOCKED\' WHERE "id" = ?', [$driveBlobId]);
        $this->runDerivativesMaintenance();
        $this->assertSame([], $this->findDerivativeStates($driveBlobId));
    }

    public function testAReleasedPdfGetsPreviewsOfItsFirstPage(): void
    {
        $this->skipWithoutPdfRenderer();
        $space = $this->createSpace('pdf-previews', ['pdf-previews']);
        $claims = static::writerClaims('account:3', ['pdf-previews']);
        $node = $this->uploadFile((int)$space['id'], 'report.pdf', DrivePdfFixtures::buildPdf(612, 792, 3), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->assertSame(['PREVIEW' => 'PENDING', 'THUMBNAIL' => 'PENDING', 'TILE' => 'PENDING'], $this->findDerivativeStates($driveBlobId));
        $this->assertSame(1, $this->countQueuedMessages('drive_render'), 'one job of drive_render');
        $this->assertSame('PENDING', $this->findListItem((int)$space['id'], 'report.pdf', $claims)['previewState'] ?? null);

        $this->deriveBlob($driveBlobId);
        $rows = $this->findDerivativeRows($driveBlobId);
        $this->assertSame(['READY', 'READY', 'READY'], array_column($rows, 'state'));
        // page 1 of a US letter page drawn at 2048 px on its long edge, then scaled down
        $this->assertSame([1583, 2048], [(int)$rows['PREVIEW']['width'], (int)$rows['PREVIEW']['height']]);
        $this->assertSame([742, 960], [(int)$rows['TILE']['width'], (int)$rows['TILE']['height']]);
        $this->assertSame([247, 320], [(int)$rows['THUMBNAIL']['width'], (int)$rows['THUMBNAIL']['height']]);
        $this->assertSame('image/webp', $rows['PREVIEW']['contentType']);
        $this->assertStringStartsWith('data:image/webp;base64,', (string)$rows['THUMBNAIL']['placeholder']);

        $item = $this->findListItem((int)$space['id'], 'report.pdf', $claims);
        $this->assertSame('READY', $item['previewState'] ?? null);
        $this->assertSame(['THUMBNAIL', 'TILE', 'PREVIEW'], $item['previewKinds'] ?? null);
        $this->assertSame((int)$node['currentVersionId'], $item['previewVersionId'] ?? null);
        $this->assertSame([1583, 2048], [$item['previewWidth'] ?? null, $item['previewHeight'] ?? null]);
        $card = static::elements(static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $node['id']]], $claims))['cards'])[0] ?? [];
        $this->assertSame('READY', $card['previewState'] ?? null, 'a PDF card carries its previews like a list item');
        $this->assertSame(['THUMBNAIL', 'TILE', 'PREVIEW'], $card['previewKinds'] ?? null);

        $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'TILE', 'cacheUntil' => time() + 600], $claims));
        $stream = $this->callBytes('GET', $delivery['url']);
        $this->assertSame(200, $stream->getStatusCode());
        $this->assertSame('image/webp', $stream->headers->get('Content-Type'));
        $webpBytes = static::body($stream);
        $this->assertSame(['RIFF', 'WEBP'], [substr($webpBytes, 0, 4), substr($webpBytes, 8, 4)]);
        $this->assertSame(404, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'THUMBNAIL'], static::userClaims('account:8'))->getStatusCode(), 'rights as for a picture');

        // the purge deletes the PDF's previews too
        $driveBlobsService = $this->getDriveBlobsService();
        $driveBlob = $driveBlobsService->find($driveBlobId, false);
        $driveBlobsService->deleteDerivedObjects($driveBlob);
        foreach (DriveBlobDerivativesService::buildStorageKeysOfBlob((string)$driveBlob->storageKey) as $storageKey) {
            $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists($storageKey));
        }
        $this->assertSame([], $this->findDerivativeStates($driveBlobId));
    }

    public function testAnEncryptedOrBrokenPdfIsFailedAndNeverTriedAgain(): void
    {
        $this->skipWithoutPdfRenderer();
        $space = $this->createSpace('pdf-broken', ['pdf-broken']);
        $claims = static::writerClaims('account:3', ['pdf-broken']);
        foreach (['locked.pdf' => DrivePdfFixtures::buildEncryptedPdf(), 'broken.pdf' => DrivePdfFixtures::buildBrokenPdf()] as $name => $pdfBytes) {
            $node = $this->uploadFile((int)$space['id'], $name, $pdfBytes, $claims)['driveNode'];
            $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
            $this->assertCount(3, $this->findDerivativeStates($driveBlobId), $name . ' is a PDF source');

            $this->deriveBlob($driveBlobId);
            $rows = $this->findDerivativeRows($driveBlobId);
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($rows, 'state'), $name);
            $this->assertSame(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, $rows['THUMBNAIL']['failureReasonCode'], $name);

            $this->deriveBlob($driveBlobId);
            $this->assertSame(1, (int)$this->findDerivativeRows($driveBlobId)['THUMBNAIL']['attempts'], 'no retry of ' . $name);
            $item = $this->findListItem((int)$space['id'], $name, $claims);
            $this->assertSame('FAILED', $item['previewState'] ?? null, $name);
            $this->assertSame([], $item['previewKinds'] ?? null, $name);
        }
    }

    public function testAPdfOverThePdfSourceLimitIsSkipped(): void
    {
        $space = $this->createSpace('pdf-large', ['pdf-large']);
        $claims = static::writerClaims('account:3', ['pdf-large']);
        $pdfBytes = DrivePdfFixtures::buildPdf();
        Config::overrideSettingForTest('CloudDrive.Server.settings.derivatives.maxPdfSourceBytes', strlen($pdfBytes) - 1);
        try {
            $this->assertSame(strlen($pdfBytes) - 1, $this->getDriveBlobDerivativesService()->getMaxPdfSourceBytes());
            $node = $this->uploadFile((int)$space['id'], 'large.pdf', $pdfBytes, $claims)['driveNode'];
            $picture = $this->uploadFile((int)$space['id'], 'small.png', DrivePictureFixtures::buildPng(40, 30), $claims)['driveNode'];
            $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
            $this->assertSame([], $this->findDerivativeStates($driveBlobId), 'no rows for a PDF over the limit');
            $this->assertSame(1, $this->countQueuedMessages('drive_render'), 'only the picture has a job');
            $item = $this->findListItem((int)$space['id'], 'large.pdf', $claims);
            $this->assertNull($item['previewState'] ?? null, 'no preview fields');
            $this->assertSame([], $item['previewKinds'] ?? null);
            $this->assertSame('PENDING', $this->findListItem((int)$space['id'], 'small.png', $claims)['previewState'] ?? null, 'the picture limit is its own');
            $this->runDerivativesMaintenance();
            $this->assertSame([], $this->findDerivativeStates($driveBlobId), 'the backfill skips it too');
            $this->assertNotNull($picture['currentVersionId'] ?? null);
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
        }
        // with the default limit the backfill requests it
        $this->runDerivativesMaintenance();
        $this->assertSame(['PREVIEW' => 'PENDING', 'THUMBNAIL' => 'PENDING', 'TILE' => 'PENDING'], $this->findDerivativeStates($driveBlobId));
    }

    public function testADatabaseWithoutTheTableWorksAsBefore(): void
    {
        $space = $this->createSpace('legacy', ['legacy']);
        $claims = static::writerClaims('account:3', ['legacy']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        $connection->executeStatement('ALTER TABLE "' . $tableName . '" RENAME TO "' . $tableName . 'Hidden"');
        try {
            $node = $this->uploadFile((int)$space['id'], 'legacy.png', DrivePictureFixtures::buildPng(20, 10), $claims)['driveNode'];
            $this->assertNotNull($node['currentVersionId'] ?? null, 'released as before');
            $item = $this->findListItem((int)$space['id'], 'legacy.png', $claims);
            $this->assertNull($item['previewState'] ?? null);
            $this->assertSame(0, $this->countQueuedMessages('drive_render'));
            $this->assertSame([], $this->runDerivativesMaintenance());
            $this->assertSame(404, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'THUMBNAIL'], $claims)->getStatusCode());
        } finally {
            $connection->executeStatement('ALTER TABLE "' . $tableName . 'Hidden" RENAME TO "' . $tableName . '"');
        }
    }

    protected function skipWithoutPdfRenderer(): void
    {
        $unavailabilityReason = $this->getDriveBlobDerivativesService()->findPdfRendererUnavailabilityReason(false);
        if ($unavailabilityReason !== null) {
            $this->markTestSkipped($unavailabilityReason);
        }
    }

    protected function deriveBlob(int $driveBlobId): void
    {
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('derive'), $this->getDriveBlobDerivativesService()->deriveBlob(...), $driveBlobId);
    }

    /** @return string[] */
    protected function runDerivativesMaintenance(): array
    {
        /** @var \DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(\DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService::class);
        return DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $driveMaintenanceService->maintainBlobDerivatives(...), false);
    }

    /**
     * The rows of a blob as a process leaves them: RUNNING with its attempts, claimed `$secondsAgo`, with the
     * `failureDetail` of earlier deaths
     */
    protected function leaveRowsRunning(int $driveBlobId, int $attempts, int $secondsAgo = 0, ?string $failureDetail = null): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "attempts" = ?, "failureDetail" = ?, "updated" = NOW() - make_interval(secs => ?) WHERE "driveBlobId" = ?',
            [DriveBlobDerivative::STATE_RUNNING, $attempts, $failureDetail, $secondsAgo, $driveBlobId]
        );
    }

    protected function findBlobIdOfVersion(int $driveFileVersionId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "driveBlobId" FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "id" = ?',
            [$driveFileVersionId]
        );
    }

    /** @return array<string, array<string, mixed>> rows by kind */
    protected function findDerivativeRows(int $driveBlobId): array
    {
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT * FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" WHERE "driveBlobId" = ? ORDER BY "kind"',
            [$driveBlobId]
        );
        return array_column($rows, null, 'kind');
    }

    /** @return array<string, string> state by kind */
    protected function findDerivativeStates(int $driveBlobId): array
    {
        return array_map(static fn(array $row): string => (string)$row['state'], $this->findDerivativeRows($driveBlobId));
    }

    protected function countQueuedMessages(string $queueName): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            [$queueName]
        );
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    protected function findListItem(int $driveSpaceId, string $name, array $claims): array
    {
        $children = static::json($this->callApi('GET', '/api/drive/spaces/' . $driveSpaceId . '/children', null, $claims));
        return array_column(static::elements($children['items'] ?? null), null, 'name')[$name] ?? [];
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }
}

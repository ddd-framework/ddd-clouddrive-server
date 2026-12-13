<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRenditionMarker;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivativesBackfill;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Libs\Config;
use DDD\Symfony\Commands\CloudDrive\DriveDerivativesBackfill;
use DDD\Symfony\Commands\CloudDrive\DriveRenditionsRetryFailed;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Previews of pictures (docs/api.md 4.11, docs/operations.md › Previews): a released picture gets PENDING derivatives
 * and a `drive_render` job; the job makes the WebP pictures; the list items carry their state and kinds; E3 with
 * `derivative` delivers them cacheable for the host's window; a trashed file answers 404; a file the decoder refuses is
 * FAILED and never tried again; the maintenance backfills older pictures; the purge deletes objects and rows; a
 * database without the table works as before. A PDF gets the same kinds from its first page (pdftoppm); an encrypted or
 * broken PDF is FAILED; a PDF over `derivatives.maxPdfSourceBytes` is skipped. An Office document gets them from page 1
 * of its PDF rendition, only where renditions are on (the rendition reused, a refused document never converted again,
 * the backfill with a dry run); a text file gets its EXCERPT.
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

    public function testPreviewsFailedByAnOutageAreMadeAgainAfterThePauseAndFinalAfterTheirRetries(): void
    {
        $space = $this->createSpace('outage', ['outage']);
        $claims = static::writerClaims('account:3', ['outage']);
        $outageBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'outage.png', DrivePictureFixtures::buildPng(60, 40), $claims)['driveNode']['currentVersionId']);
        $recentBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'recent.png', DrivePictureFixtures::buildPng(61, 40), $claims)['driveNode']['currentVersionId']);
        $damagedBlobId = $this->findBlobIdOfVersion((int)$this->uploadFile((int)$space['id'], 'damaged.png', DrivePictureFixtures::buildPng(62, 40), $claims)['driveNode']['currentVersionId']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.retryPauseHours', 6);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.maxRetries', 1);
        try {
            // the store failed through every attempt seven hours ago; another one an hour ago; a damaged picture
            $this->leaveRowsFailed($outageBlobId, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, 7 * 3600, '5 jobs ended without a result');
            $this->leaveRowsFailed($recentBlobId, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, 3600, '5 jobs ended without a result');
            $this->leaveRowsFailed($damagedBlobId, DriveBlobDerivative::FAILURE_UNDECODABLE, 7 * 3600, 'not a picture');
            $resultLines = $this->runDerivativesMaintenance();
            $outageRows = $this->findDerivativeRows($outageBlobId);
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($outageRows, 'state'), 'after the pause: made again');
            $this->assertSame(DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '1', $outageRows['TILE']['failureDetail']);
            $this->assertNull($outageRows['TILE']['failureReasonCode']);
            $this->assertSame(1, $this->countQueuedMessages('drive_render'), 'its job is sent in the same run');
            $this->assertStringContainsString('3 retried after an outage', implode("\n", $resultLines));
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($recentBlobId), 'state'), 'within the pause: waits');
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($damagedBlobId), 'state'), 'the file\'s own reason stays final');

            // the outage lasts: its attempts run out again, the retry count stays beside the exhaustion
            $connection->executeStatement(
                'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "attempts" = 99, "updated" = NOW() - make_interval(secs => ?) WHERE "driveBlobId" = ?',
                [DriveBlobDerivativesService::DEFAULT_PENDING_RESEND_SECONDS * 2, $outageBlobId]
            );
            $this->runDerivativesMaintenance();
            $outageRows = $this->findDerivativeRows($outageBlobId);
            $this->assertSame(DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, $outageRows['TILE']['failureReasonCode']);
            $this->assertStringEndsWith('(' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '1)', (string)$outageRows['TILE']['failureDetail']);

            // heal.maxRetries 1 used up: final RETRIES_EXHAUSTED, never sent again
            $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);
            $connection->executeStatement('UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "failedAt" = NOW() - INTERVAL \'7 hours\' WHERE "driveBlobId" = ?', [$outageBlobId]);
            $this->runDerivativesMaintenance();
            $outageRows = $this->findDerivativeRows($outageBlobId);
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($outageRows, 'state'));
            $this->assertSame(DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED, $outageRows['PREVIEW']['failureReasonCode']);
            $this->assertSame(0, $this->countQueuedMessages('drive_render'));
            $this->runDerivativesMaintenance();
            $this->assertSame(DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED, $this->findDerivativeRows($outageBlobId)['PREVIEW']['failureReasonCode'], 'final');
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
        }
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
        $this->assertSame(['EXCERPT' => 'PENDING'], $this->findDerivativeStates($this->findBlobIdOfVersion((int)$text['currentVersionId'])), 'a text file gets its excerpt, no pictures');
        $this->assertSame(2, $this->countQueuedMessages('drive_render'));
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

    public function testAnOfficeDocumentGetsThePicturesOfItsRenditionOnlyWhereRenditionsAreOn(): void
    {
        $this->skipWithoutPdfRenderer();
        $space = $this->createSpace('office-previews', ['office-previews']);
        $claims = static::writerClaims('account:3', ['office-previews']);
        // renditions off (the package default): no rows, no job, no preview fields, as before
        $node = $this->uploadFile((int)$space['id'], 'memo.docx', static::buildDocx('memo'), $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->assertSame([], $this->findDerivativeStates($driveBlobId));
        $this->assertNull($this->findListItem((int)$space['id'], 'memo.docx', $claims)['previewState'] ?? null);
        $this->assertSame(0, $this->countQueuedMessages('drive_render'));
        $driveBlobDerivativesService = $this->getDriveBlobDerivativesService();
        $officeOff = $this->backfill([DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE], true);
        $this->assertSame(0, $officeOff->officeBlobs);
        $this->assertNotNull($officeOff->officeSkippedReason, 'the dry run says why Office documents are left out');
        $this->assertStringContainsString('officeRenditions.enabled', (string)$officeOff->officeSkippedReason, 'the reason names the switch that is off');

        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.isolation', 'sameUid');
        try {
            $this->assertTrue($driveBlobDerivativesService->isOfficePreviewEnabled());
            $dryRun = $this->backfill([DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE], true);
            $this->assertSame([1, [$driveBlobId]], [$dryRun->officeBlobs, $dryRun->driveBlobIds]);
            $this->assertSame([], $this->findDerivativeStates($driveBlobId), 'a dry run writes nothing');
            $this->assertSame(0, $this->countQueuedMessages('drive_render'));

            $this->assertSame(1, $this->backfill([DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE])->officeBlobs);
            $rows = $this->findDerivativeRows($driveBlobId);
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($rows, 'state'));
            $this->assertSame(DriveBlobDerivativesService::PRIORITY_BACKFILL - DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET, (int)$rows['THUMBNAIL']['priority']);
            $this->assertSame(1, $this->countDelayedMessages('drive_render'), 'the job of an Office document waits behind the pictures');

            // the rendition exists already (a reader asked for it): reused, never converted again
            $driveBlobsService = $this->getDriveBlobsService();
            $driveBlob = $driveBlobsService->find($driveBlobId, false);
            $renditionStorageKey = DriveOfficeRenditionsService::buildRenditionStorageKey((string)$driveBlob->storageKey);
            $driveBlobsService->getObjectStorage()->putObject($renditionStorageKey, DrivePdfFixtures::buildPdf(595, 842, 2), 'application/pdf');
            $this->deriveBlob($driveBlobId);
            $rows = $this->findDerivativeRows($driveBlobId);
            $this->assertSame(['READY', 'READY', 'READY'], array_column($rows, 'state'));
            $this->assertSame([1448, 2048], [(int)$rows['PREVIEW']['width'], (int)$rows['PREVIEW']['height']], 'page 1 of the A4 rendition');
            $item = $this->findListItem((int)$space['id'], 'memo.docx', $claims);
            $this->assertSame('READY', $item['previewState'] ?? null);
            $this->assertSame(['THUMBNAIL', 'TILE', 'PREVIEW'], $item['previewKinds'] ?? null);
            $this->assertNull($item['previewExcerpt'] ?? null);
            $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'TILE'], $claims));
            $this->assertSame('image/webp', $this->callBytes('GET', $delivery['url'])->headers->get('Content-Type'));

            // a new upload with renditions on: rows at release, less priority, the job delayed
            $fresh = $this->uploadFile((int)$space['id'], 'sheet.xlsx', static::buildXlsx('sheet'), $claims)['driveNode'];
            $freshBlobId = $this->findBlobIdOfVersion((int)$fresh['currentVersionId']);
            $freshRows = $this->findDerivativeRows($freshBlobId);
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($freshRows, 'state'));
            $this->assertSame(DriveBlobDerivativesService::PRIORITY_RELEASE - DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET, (int)$freshRows['TILE']['priority']);

            // a document the converter refused before: FAILED, not converted again
            $freshBlob = $driveBlobsService->find($freshBlobId, false);
            $driveBlobsService->getObjectStorage()->putObject(
                DriveOfficeRenditionsService::buildFailureMarkerStorageKey((string)$freshBlob->storageKey),
                DriveOfficeRenditionMarker::createFailure(DriveOfficeRenditionsService::FAILURE_NOT_A_DOCUMENT, time())->toStoredJson(),
                'application/json'
            );
            $this->deriveBlob($freshBlobId);
            $freshRows = $this->findDerivativeRows($freshBlobId);
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($freshRows, 'state'));
            $this->assertSame(DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE, $freshRows['THUMBNAIL']['failureReasonCode']);
            $this->assertStringContainsString(DriveOfficeRenditionsService::FAILURE_NOT_A_DOCUMENT, (string)$freshRows['THUMBNAIL']['failureDetail']);
            $this->assertFalse($driveBlobsService->getObjectStorage()->objectExists(DriveOfficeRenditionsService::buildRenditionStorageKey((string)$freshBlob->storageKey)));

            // renditions switched off while a job waits: NOT_APPLICABLE; on again, the backfill asks once more
            $later = $this->uploadFile((int)$space['id'], 'slides.pptx', static::buildPptx('slides'), $claims)['driveNode'];
            $laterBlobId = $this->findBlobIdOfVersion((int)$later['currentVersionId']);
            Config::overrideSettingForTest('CloudDrive.Server.settings.derivatives.office.enabled', false);
            $this->assertFalse($driveBlobDerivativesService->isOfficePreviewEnabled(), 'a tenant can switch the conversion at upload off');
            $this->deriveBlob($laterBlobId);
            $laterRows = $this->findDerivativeRows($laterBlobId);
            $this->assertSame(['NOT_APPLICABLE', 'NOT_APPLICABLE', 'NOT_APPLICABLE'], array_column($laterRows, 'state'));
            $this->assertSame(DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF, $laterRows['TILE']['failureReasonCode']);
            Config::overrideSettingForTest('CloudDrive.Server.settings.derivatives.office.enabled', true);
            $this->assertSame([$laterBlobId], $this->backfill([DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE])->driveBlobIds, 'only the switched-off one: the refused one stays FAILED');
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($this->findDerivativeRows($laterBlobId), 'state'));
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
        }
    }

    public function testATextFileGetsAnExcerptOfItsFirstLines(): void
    {
        $space = $this->createSpace('excerpts', ['excerpts']);
        $claims = static::writerClaims('account:3', ['excerpts']);
        $text = "\n\n# Release notes\r\n\n\n\tfixed: Invoice\u{202E}fdp.exe\nline\x07bell\n<b>not bold</b>\n" . str_repeat("more\n", 40);
        $node = $this->uploadFile((int)$space['id'], 'notes.md', $text, $claims)['driveNode'];
        $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        $this->assertSame(['EXCERPT' => 'PENDING'], $this->findDerivativeStates($driveBlobId));
        $this->assertSame('PENDING', $this->findListItem((int)$space['id'], 'notes.md', $claims)['previewState'] ?? null);

        $this->deriveBlob($driveBlobId);
        $row = $this->findDerivativeRows($driveBlobId)['EXCERPT'];
        $this->assertSame([DriveBlobDerivative::STATE_READY, DriveBlobDerivative::VARIANT_TEXT, 'text/plain'], [$row['state'], $row['variant'], $row['contentType']]);
        $this->assertNull($row['storageKey'], 'no object');
        $expectedExcerpt = "# Release notes\n\n    fixed: Invoice<U+202E>fdp.exe\nline<U+0007>bell\n<b>not bold</b>\nmore\nmore\nmore";
        $this->assertSame($expectedExcerpt, $row['placeholder']);

        $item = $this->findListItem((int)$space['id'], 'notes.md', $claims);
        $this->assertSame('READY', $item['previewState'] ?? null);
        $this->assertSame([], $item['previewKinds'] ?? null);
        $this->assertSame($expectedExcerpt, $item['previewExcerpt'] ?? null);
        $this->assertSame((int)$node['currentVersionId'], $item['previewVersionId'] ?? null);
        $card = static::elements(static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $node['id']]], $claims))['cards'])[0] ?? [];
        $this->assertSame($expectedExcerpt, $card['previewExcerpt'] ?? null, 'a card carries the excerpt like a list item');
        $this->assertNotSame(200, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => 'THUMBNAIL'], $claims)->getStatusCode(), 'no picture of a text file');

        // a long file: only its start is read
        $long = $this->uploadFile((int)$space['id'], 'big.csv', str_repeat("a;b;c\n", 20000), $claims)['driveNode'];
        $longBlobId = $this->findBlobIdOfVersion((int)$long['currentVersionId']);
        $this->deriveBlob($longBlobId);
        $this->assertSame(implode("\n", array_fill(0, 8, 'a;b;c')), $this->findDerivativeRows($longBlobId)['EXCERPT']['placeholder']);

        // nothing printable: NOT_APPLICABLE
        $blank = $this->uploadFile((int)$space['id'], 'blank.txt', "  \n\t\n", $claims)['driveNode'];
        $blankBlobId = $this->findBlobIdOfVersion((int)$blank['currentVersionId']);
        $this->deriveBlob($blankBlobId);
        $blankRow = $this->findDerivativeRows($blankBlobId)['EXCERPT'];
        $this->assertSame([DriveBlobDerivative::STATE_NOT_APPLICABLE, DriveBlobDerivative::FAILURE_NO_TEXT], [$blankRow['state'], $blankRow['failureReasonCode']]);
        $this->assertNull($this->findListItem((int)$space['id'], 'blank.txt', $claims)['previewExcerpt'] ?? null);

        // an HTML file is active content: no excerpt
        $html = $this->uploadFile((int)$space['id'], 'page.html', '<html><body>x</body></html>', $claims)['driveNode'];
        $this->assertSame([], $this->findDerivativeStates($this->findBlobIdOfVersion((int)$html['currentVersionId'])));
    }

    public function testTheBackfillCommandCountsOnADryRunAndRequestsOnARealRun(): void
    {
        $space = $this->createSpace('backfill-command', ['backfill-command']);
        $claims = static::writerClaims('account:3', ['backfill-command']);
        $picture = $this->uploadFile((int)$space['id'], 'a.png', DrivePictureFixtures::buildPng(20, 20), $claims)['driveNode'];
        $text = $this->uploadFile((int)$space['id'], 'b.txt', 'hello', $claims)['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM "' . DBDriveBlobDerivativeModel::getTableName() . '"');
        $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);

        $dryRunOutput = $this->runBackfillCommand(['--dryRun' => true]);
        $this->assertStringContainsString('PICTURE: 1 blobs would be requested', $dryRunOutput);
        $this->assertStringContainsString('TEXT: 1 blobs would be requested', $dryRunOutput);
        $this->assertStringContainsString('OFFICE skipped', $dryRunOutput);
        $this->assertSame(0, $this->countQueuedMessages('drive_render'));

        $output = $this->runBackfillCommand(['--family' => ['TEXT']]);
        $this->assertStringContainsString('TEXT: 1 blobs requested', $output);
        $this->assertStringNotContainsString('PICTURE', $output);
        $this->assertSame(['EXCERPT' => 'PENDING'], $this->findDerivativeStates($this->findBlobIdOfVersion((int)$text['currentVersionId'])));
        $this->assertSame([], $this->findDerivativeStates($this->findBlobIdOfVersion((int)$picture['currentVersionId'])));
        $this->assertSame(1, $this->countQueuedMessages('drive_render'));
    }

    public function testRenditionsRetryFailedConvertsAgainWhatAFailureMarkerBlocked(): void
    {
        $this->skipWithoutPdfRenderer();
        $space = $this->createSpace('rendition-retry', ['rendition-retry']);
        $claims = static::writerClaims('account:3', ['rendition-retry']);
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.isolation', 'sameUid');
        try {
            $driveBlobsService = $this->getDriveBlobsService();
            $objectStorage = $driveBlobsService->getObjectStorage();
            // two documents refused by an earlier setup: markers CONVERSION and NOT_A_DOCUMENT, previews FAILED
            $blobIdsByReason = [];
            foreach (['memo.docx' => DriveOfficeRenditionsService::FAILURE_CONVERSION, 'broken.docx' => DriveOfficeRenditionsService::FAILURE_NOT_A_DOCUMENT] as $fileName => $markerReasonCode) {
                $node = $this->uploadFile((int)$space['id'], $fileName, static::buildDocx($fileName), $claims)['driveNode'];
                $driveBlobId = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
                $driveBlob = $driveBlobsService->find($driveBlobId, false);
                $objectStorage->putObject(
                    DriveOfficeRenditionsService::buildFailureMarkerStorageKey((string)$driveBlob->storageKey),
                    DriveOfficeRenditionMarker::createFailure($markerReasonCode, time() - 86400 * 30)->toStoredJson(),
                    'application/json'
                );
                $this->deriveBlob($driveBlobId);
                $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($driveBlobId), 'state'));
                $this->assertSame(DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE, $this->findDerivativeRows($driveBlobId)['TILE']['failureReasonCode']);
                $blobIdsByReason[$markerReasonCode] = $driveBlobId;
            }
            $conversionBlobId = $blobIdsByReason[DriveOfficeRenditionsService::FAILURE_CONVERSION];
            $otherBlobId = $blobIdsByReason[DriveOfficeRenditionsService::FAILURE_NOT_A_DOCUMENT];
            $conversionBlob = $driveBlobsService->find($conversionBlobId, false);
            $conversionMarkerKey = DriveOfficeRenditionsService::buildFailureMarkerStorageKey((string)$conversionBlob->storageKey);
            EntityManagerFactory::getInstance()->getConnection()->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);

            // the dry run lists the blobs of the reason and changes nothing
            $dryRunCommandTester = new CommandTester(new DriveRenditionsRetryFailed());
            $this->assertSame(Command::SUCCESS, $dryRunCommandTester->execute(['--reason' => ['CONVERSION'], '--dryRun' => true]));
            $this->assertStringContainsString(sprintf('CONVERSION: 1 blobs would be converted again: %d', $conversionBlobId), $dryRunCommandTester->getDisplay());
            $this->assertStringNotContainsString('NOT_A_DOCUMENT', $dryRunCommandTester->getDisplay());
            $this->assertTrue($objectStorage->objectExists($conversionMarkerKey), 'the dry run keeps the marker');
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($conversionBlobId), 'state'));
            $this->assertSame(0, $this->countQueuedMessages('drive_render'));

            // the run: marker deleted, previews PENDING, the job sent; the other reason untouched
            $commandTester = new CommandTester(new DriveRenditionsRetryFailed());
            $this->assertSame(Command::SUCCESS, $commandTester->execute(['--reason' => ['CONVERSION']]));
            $this->assertStringContainsString('1 blobs: 1 failure markers deleted, 3 previews back to PENDING, 1 jobs sent', preg_replace('/\s+/', ' ', $commandTester->getDisplay()));
            $this->assertFalse($objectStorage->objectExists($conversionMarkerKey));
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($this->findDerivativeRows($conversionBlobId), 'state'));
            $this->assertSame(0, (int)$this->findDerivativeRows($conversionBlobId)['TILE']['attempts']);
            $this->assertSame(1, $this->countQueuedMessages('drive_render'));
            $this->assertSame(['FAILED', 'FAILED', 'FAILED'], array_column($this->findDerivativeRows($otherBlobId), 'state'), 'a reason not named stays FAILED');

            // the job now converts: with the rendition in place (the converter's part) the previews are made
            $objectStorage->putObject(DriveOfficeRenditionsService::buildRenditionStorageKey((string)$conversionBlob->storageKey), DrivePdfFixtures::buildPdf(595, 842, 1), 'application/pdf');
            $this->deriveBlob($conversionBlobId);
            $this->assertSame(['READY', 'READY', 'READY'], array_column($this->findDerivativeRows($conversionBlobId), 'state'));

            // --blob without --reason: any marker; --limit 0 is refused
            $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveRenditionsRetryFailed()))->execute(['--blob' => [(string)$otherBlobId]]));
            $this->assertSame(['PENDING', 'PENDING', 'PENDING'], array_column($this->findDerivativeRows($otherBlobId), 'state'));
            $this->assertSame(Command::FAILURE, (new CommandTester(new DriveRenditionsRetryFailed()))->execute(['--limit' => '0']));
            $this->assertSame(Command::FAILURE, (new CommandTester(new DriveRenditionsRetryFailed()))->execute(['--reason' => ['conversion; DROP']]));
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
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

    /** The rows of a blob FAILED for `$failureReasonCode` `$secondsAgo` */
    protected function leaveRowsFailed(int $driveBlobId, string $failureReasonCode, int $secondsAgo, string $failureDetail): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "attempts" = 5, "failureReasonCode" = ?, "failureDetail" = ?, "failedAt" = NOW() - make_interval(secs => ?), "updated" = NOW() - make_interval(secs => ?) WHERE "driveBlobId" = ?',
            [DriveBlobDerivative::STATE_FAILED, $failureReasonCode, $failureDetail, $secondsAgo, $secondsAgo, $driveBlobId]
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

    /** @param string[] $sourceFamilies */
    protected function backfill(array $sourceFamilies, bool $isDryRun = false): DriveBlobDerivativesBackfill
    {
        return DriveCallContextService::instance()->runWithClaims(
            DriveCallClaims::forSystem('backfill'),
            fn(): DriveBlobDerivativesBackfill => $this->getDriveBlobDerivativesService()->backfillDerivatives($sourceFamilies, 100, $isDryRun)
        );
    }

    protected function countDelayedMessages(string $queueName): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ? AND available_at > NOW() + INTERVAL \'30 seconds\'',
            [$queueName]
        );
    }

    /** @param array<string, mixed> $options */
    protected function runBackfillCommand(array $options): string
    {
        $commandTester = new CommandTester(new DriveDerivativesBackfill());
        $this->assertSame(Command::SUCCESS, $commandTester->execute($options));
        return $commandTester->getDisplay();
    }

    protected static function buildDocx(string $text): string
    {
        return static::buildOfficeZip('application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', 'word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p></w:body></w:document>');
    }

    protected static function buildXlsx(string $text): string
    {
        return static::buildOfficeZip('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml', 'xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="' . $text . '" sheetId="1"/></sheets></workbook>');
    }

    protected static function buildPptx(string $text): string
    {
        return static::buildOfficeZip('application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml', 'ppt/presentation.xml', '<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><!-- ' . $text . ' --></p:presentation>');
    }

    /** A minimal OOXML container: `[Content_Types].xml` first, the main part, its relationship */
    protected static function buildOfficeZip(string $mainContentType, string $mainPartName, string $mainPartXml): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'office-fixture');
        $zipArchive = new \ZipArchive();
        $zipArchive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zipArchive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/' . $mainPartName . '" ContentType="' . $mainContentType . '"/></Types>');
        $zipArchive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="' . $mainPartName . '"/></Relationships>');
        $zipArchive->addFromString($mainPartName, '<?xml version="1.0" encoding="UTF-8"?>' . $mainPartXml);
        $zipArchive->close();
        $zipBytes = (string)file_get_contents($zipPath);
        unlink($zipPath);
        return $zipBytes;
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

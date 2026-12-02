<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Tests\CloudDriveServer\Support\CallbackOnReadStream;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * Single-PUT uploads write one object per attempt and point the row at it by compare and set; the completion holds the
 * row FOR UPDATE. A PUT whose bytes land after the completion never becomes the blob's content (it would otherwise
 * replace bytes the scan already passed), and attempt objects no row points at are swept.
 */
class UploadAttemptsTest extends ServerApiTestCase
{
    protected array $raceClaims = [];

    protected int $raceDriveBlobId = 0;

    protected ?DriveServiceConflictException $raceConflict = null;

    /** The suite's store outlives the emptied tables and ids start at 1 again: attempt prefixes start empty here */
    protected function setUp(): void
    {
        parent::setUp();
        $objectStorage = static::getBlobsService()->getObjectStorage();
        for ($round = 0; $round < 10; $round++) {
            $keys = [];
            foreach ($objectStorage->listObjects('')->getElements() as $objectStorageObject) {
                $keys[] = $objectStorageObject->key;
            }
            if ($keys === []) {
                return;
            }
            $objectStorage->deleteObjects($keys);
        }
    }

    public function testAPutWhoseBytesLandAfterTheCompletionNeverBecomesTheContent(): void
    {
        $space = $this->createSpace('library', ['library']);
        $this->raceClaims = static::writerClaims('account:1', ['library']);
        $reservation = $this->reserve((int)$space['id'], 'race.txt', 3, 'race-reserve');
        $this->raceDriveBlobId = (int)$reservation['driveBlobId'];
        $this->assertSame(200, $this->putContent($reservation, 'AAA')->getStatusCode());
        // PUT B passed every check; while its bytes arrive, the upload of A is completed (and ingested)
        $staleBlob = static::getBlobsService()->find($this->raceDriveBlobId, false);
        $this->assertSame(DriveBlob::STATE_UPLOADING, $staleBlob->state);
        $stream = CallbackOnReadStream::open('BBB', $this->completeRaceUpload(...));
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), $this->writeStaleContent(...), $staleBlob, $stream);
        $node = $this->findNodeOfBlob($this->raceDriveBlobId);
        $this->assertSame('AAA', $this->callApi('GET', '/api/drive/nodes/' . $node . '/bytes', null, $this->raceClaims)->getContent(), 'the blob keeps the bytes that were scanned');
        $this->assertInstanceOf(DriveServiceConflictException::class, $this->raceConflict, 'the late PUT is refused');
        $this->assertSame(DriveReasonCodes::UPLOAD_COMPLETED, $this->raceConflict->reasonCode);
        $this->assertStringContainsString('while this content arrived', $this->raceConflict->getMessage(), 'refused by the compare and set, after the bytes');
        $storageKey = static::findStorageKey($this->raceDriveBlobId);
        $this->assertSame([$storageKey], $this->listAttemptKeys((int)$space['id'], $this->raceDriveBlobId), 'the late attempt object is deleted');
    }

    public function testASecondPutReplacesTheFirstAndItsObjectIsDeleted(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library']);
        $reservation = $this->reserve((int)$space['id'], 'twice.txt', 3, 'twice-reserve', $claims);
        $this->assertSame(200, $this->putContent($reservation, 'AAA')->getStatusCode());
        $this->assertSame(200, $this->putContent($reservation, 'CCC')->getStatusCode());
        $driveBlobId = (int)$reservation['driveBlobId'];
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $driveBlobId . '/complete', ['name' => 'twice.txt'], $claims, 'twice-complete');
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
        $node = static::json($complete)['driveNode'];
        $this->assertSame('CCC', $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims)->getContent());
        $this->assertSame([static::findStorageKey($driveBlobId)], $this->listAttemptKeys((int)$space['id'], $driveBlobId), 'the replaced attempt is deleted after the commit');
        $completedPut = $this->putContent($reservation, 'DDD');
        $this->assertContains($completedPut->getStatusCode(), [403, 409], 'a completed upload takes no bytes');
        $this->assertSame('CCC', $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims)->getContent());
    }

    public function testAttemptObjectsNoRowPointsAtAreSwept(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library']);
        $driveBlobsService = static::getBlobsService();
        $objectStorage = $driveBlobsService->getObjectStorage();
        // a completed upload with the object of an attempt that crashed between its PUT and its compare and set
        $completed = $this->reserve((int)$space['id'], 'kept.txt', 3, 'kept-reserve', $claims);
        $completedBlobId = (int)$completed['driveBlobId'];
        $this->assertSame(200, $this->putContent($completed, 'AAA')->getStatusCode());
        $orphanKey = DriveBlobsService::buildUploadAttemptStorageKey((int)$space['id'], $completedBlobId);
        $objectStorage->putObject($orphanKey, 'ZZZ', 'text/plain');
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $completedBlobId . '/complete', ['name' => 'kept.txt'], $claims, 'kept-complete');
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
        // an upload still open: its attempts are left alone (another attempt may still point the row at its object)
        $open = $this->reserve((int)$space['id'], 'open.txt', 3, 'open-reserve', $claims);
        $openBlobId = (int)$open['driveBlobId'];
        $this->assertSame(200, $this->putContent($open, 'OOO')->getStatusCode());
        $openOrphanKey = DriveBlobsService::buildUploadAttemptStorageKey((int)$space['id'], $openBlobId);
        $objectStorage->putObject($openOrphanKey, 'YYY', 'text/plain');

        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveMaintenanceService = static::getMaintenanceService();
        $this->assertSame([], $driveMaintenanceService->sweepUploadAttempts(false), 'nothing before the sweep time');
        $connection->executeStatement('UPDATE "DriveBlobs" SET "uploadAttemptsSweepAfter" = NOW() - INTERVAL \'1 minute\' WHERE "id" IN (?, ?)', [$completedBlobId, $openBlobId]);
        $this->assertSame(['would delete upload attempt ' . $orphanKey . ' of blob ' . $completedBlobId], $driveMaintenanceService->sweepUploadAttempts(true));
        $this->assertTrue($objectStorage->objectExists($orphanKey), 'a dry run deletes nothing');
        $this->assertSame(['deleted upload attempt ' . $orphanKey . ' of blob ' . $completedBlobId], $driveMaintenanceService->sweepUploadAttempts(false));
        $this->assertFalse($objectStorage->objectExists($orphanKey));
        $this->assertSame([static::findStorageKey($completedBlobId)], $this->listAttemptKeys((int)$space['id'], $completedBlobId), 'the blob keeps its object');
        $this->assertNull($connection->fetchOne('SELECT "uploadAttemptsSweepAfter" FROM "DriveBlobs" WHERE "id" = ?', [$completedBlobId]), 'the mark is cleared');
        $this->assertTrue($objectStorage->objectExists($openOrphanKey), 'an open upload is not swept');
        $this->assertSame([], $driveMaintenanceService->sweepUploadAttempts(false), 'the next run finds nothing');
        $this->assertSame('AAA', $this->callApi('GET', '/api/drive/nodes/' . static::json($complete)['driveNode']['id'] . '/bytes', null, $claims)->getContent());

        // an erase takes whatever is left below the space's attempt prefix, the open upload's orphan included
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), $driveMaintenanceService->eraseSpace(...), static::getSpacesService()->find((int)$space['id'], false));
        $this->assertSame([], $objectStorage->listObjects(DriveBlobsService::buildUploadAttemptSpacePrefix((int)$space['id']))->getElements());
    }

    /** The completion of the race's upload of A, while the bytes of B are being read */
    public function completeRaceUpload(): void
    {
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $this->raceDriveBlobId . '/complete', ['name' => 'race.txt'], $this->raceClaims, 'race-complete');
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
    }

    /** @param resource $stream */
    public function writeStaleContent(DriveBlob $staleBlob, mixed $stream): void
    {
        try {
            static::getBlobsService()->writeUploadContent($staleBlob, $stream, 3);
        } catch (DriveServiceConflictException $driveServiceConflictException) {
            $this->raceConflict = $driveServiceConflictException;
        }
    }

    /** @return array<string, mixed> the reservation */
    protected function reserve(int $driveSpaceId, string $fileName, int $sizeBytes, string $operationKey, ?array $claims = null): array
    {
        $reservation = $this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/uploads', ['sizeBytes' => $sizeBytes, 'contentType' => 'text/plain', 'fileName' => $fileName], $claims ?? $this->raceClaims, $operationKey);
        $this->assertSame(200, $reservation->getStatusCode(), (string)$reservation->getContent());
        return static::json($reservation)['reservation'];
    }

    /** @param array<string, mixed> $reservation */
    protected function putContent(array $reservation, string $content): \Symfony\Component\HttpFoundation\Response
    {
        return $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
    }

    /** @return string[] the objects below the blob's attempt prefix */
    protected function listAttemptKeys(int $driveSpaceId, int $driveBlobId): array
    {
        $keys = [];
        foreach (static::getBlobsService()->getObjectStorage()->listObjects(DriveBlobsService::buildUploadAttemptBlobPrefix($driveSpaceId, $driveBlobId))->getElements() as $objectStorageObject) {
            $keys[] = $objectStorageObject->key;
        }
        return $keys;
    }

    protected function findNodeOfBlob(int $driveBlobId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveNodeId" FROM "DriveFileVersions" WHERE "driveBlobId" = ? ORDER BY "id" DESC LIMIT 1', [$driveBlobId]);
    }

    protected static function findStorageKey(int $driveBlobId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "storageKey" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
    }

    protected static function getBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected static function getSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected static function getMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}

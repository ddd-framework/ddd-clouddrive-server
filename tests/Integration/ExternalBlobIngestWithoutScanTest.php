<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * K11 with `isScanned` false: the host shows a connected drive's file whose provider scanned it. The blob of the
 * EXTERNAL space is released after the type policy without the malware scan and keeps no scan record; it is never
 * reused for a write of equal content, a copy of it into a space of ours is scanned there, and a blob of any other
 * space is refused.
 */
class ExternalBlobIngestWithoutScanTest extends ServerApiTestCase
{
    public function testAnExternalBlobIsReleasedWithoutTheScanAndNeverPassesAsScanned(): void
    {
        $external = $this->createSpace('external:drive:unscanned', [], 'externalDrive');
        $library = $this->createSpace('library-unscanned', ['library-unscanned']);
        $writer = static::writerClaims('account:1', ['library-unscanned'], ['WRITE']);

        $unscannedBlobId = $this->storeExternalBlob((int)$external['id'], 'seen.txt', 'shown bytes', false, 'k-unscanned');
        $this->assertSame('RELEASED', $this->findBlobRow($unscannedBlobId)['state']);
        $this->assertNull($this->findBlobRow($unscannedBlobId)['scanLimitBytes'], 'released without a scan record');
        $delivery = static::json($this->callApi('POST', '/api/drive/system/blobs/' . $unscannedBlobId . '/deliveries', ['fileName' => 'seen.txt'], static::systemClaims()));
        $this->assertSame('shown bytes', static::body($this->callBytes('GET', (string)$delivery['url'])), 'served for viewing');

        $scannedBlobId = $this->storeExternalBlob((int)$external['id'], 'seen.txt', 'shown bytes', true, 'k-scanned');
        $this->assertNotSame($unscannedBlobId, $scannedBlobId, 'the unscanned blob is never answered as known content');
        $this->assertNotNull($this->findBlobRow($scannedBlobId)['scanLimitBytes'], 'a scanned ingest records its scan');

        $copy = static::json($this->callApi('POST', '/api/drive/system/blobs/' . $unscannedBlobId . '/copies', ['targetDriveSpaceId' => $library['id']], static::systemClaims(), 'k15-unscanned'))['reservation'];
        $refused = $this->callApi('POST', '/api/drive/system/blobs/' . $copy['driveBlobId'] . '/ingest', ['fileName' => 'copy.txt', 'isScanned' => false], static::systemClaims(), 'k11-own-space');
        $this->assertSame(400, $refused->getStatusCode(), (string)$refused->getContent());
        $this->assertSame('NOT_EXTERNAL_SPACE', static::json($refused)['reasonCode'] ?? null, 'a space of ours is always scanned');
        $written = $this->callApi('POST', '/api/drive/uploads/' . $copy['driveBlobId'] . '/complete', ['name' => 'copy.txt'], $writer, 'k15-unscanned-complete');
        $this->assertSame(200, $written->getStatusCode(), (string)$written->getContent());
        $copiedBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "version"."driveBlobId" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?',
            [(int)static::json($written)['driveNode']['id']]
        );
        $copiedBlob = $this->findBlobRow($copiedBlobId);
        $this->assertSame('RELEASED', $copiedBlob['state']);
        $this->assertNotNull($copiedBlob['scanLimitBytes'], 'the copy into a space of ours is scanned there');
    }

    /** K9, F3 and K11 of an EXTERNAL space; answers the blob the intake keeps */
    protected function storeExternalBlob(int $driveSpaceId, string $fileName, string $content, bool $isScanned, string $keyPrefix): int
    {
        $reservation = static::json($this->callApi('POST', '/api/drive/system/spaces/' . $driveSpaceId . '/blobs', ['sizeBytes' => strlen($content), 'contentType' => 'text/plain', 'fileName' => $fileName, 'sha256' => hash('sha256', $content)], static::systemClaims(), $keyPrefix . '-k9'))['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $this->assertSame(200, $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservation['uploadToken']])->getStatusCode());
        }
        $ingested = $this->callApi('POST', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/ingest', ['fileName' => $fileName, 'isScanned' => $isScanned], static::systemClaims(), $keyPrefix . '-k11');
        $this->assertSame(200, $ingested->getStatusCode(), (string)$ingested->getContent());
        return (int)static::json($ingested)['driveBlob']['id'];
    }

    /** @return array<string, mixed> */
    protected function findBlobRow(int $driveBlobId): array
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative('SELECT "id", "state", "scanLimitBytes" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
        $this->assertIsArray($row, 'the blob exists');
        return $row;
    }
}

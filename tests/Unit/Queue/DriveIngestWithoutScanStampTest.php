<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestWithoutScanStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;

/**
 * K11's `isScanned` false in multi-tenant mode: the ingest job of an EXTERNAL space's blob carries it as a stamp, never
 * as a field of the queue schema, so the body of the row is the one a consumer of an earlier release reads (it drops
 * the stamp and scans) and a row of an earlier release decodes as a scanned job.
 */
class DriveIngestWithoutScanStampTest extends TestCase
{
    public function testAJobWithoutTheScanTravelsAsAStampAndKeepsTheBodyOfAScannedJob(): void
    {
        $driveQueueJsonCodec = new DriveQueueJsonCodec();
        $unscannedMessage = new DriveIngestBlobMessage(41, 'report.pdf');
        $unscannedMessage->isScanned = false;
        $unscannedRow = $driveQueueJsonCodec->encode(new Envelope($unscannedMessage));
        $scannedRow = $driveQueueJsonCodec->encode(new Envelope(new DriveIngestBlobMessage(41, 'report.pdf')));

        $this->assertArrayHasKey(DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestWithoutScanStamp::class, $unscannedRow['headers']);
        $this->assertArrayNotHasKey(DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestWithoutScanStamp::class, $scannedRow['headers'], 'a scanned job carries no stamp');
        $this->assertStringNotContainsString('isScanned', $unscannedRow['body'], 'never a field of the body');
        $this->assertSame(
            array_keys(json_decode($scannedRow['body'], true)),
            array_keys(json_decode($unscannedRow['body'], true)),
            'the fields an earlier consumer checks are unchanged'
        );
    }

    public function testTheStampRoundTripsSignedAndARowWithoutItIsAScannedJob(): void
    {
        $unscannedMessage = new DriveIngestBlobMessage(42, 'notes.txt');
        $unscannedMessage->isScanned = false;
        $driveQueueSerializer = new DriveQueueSerializer();
        $decodedMessage = $driveQueueSerializer->decode($driveQueueSerializer->encode(new Envelope($unscannedMessage)))->getMessage();
        $this->assertInstanceOf(DriveIngestBlobMessage::class, $decodedMessage);
        $this->assertFalse($decodedMessage->isScanned);

        $driveQueueJsonCodec = new DriveQueueJsonCodec();
        $row = $driveQueueJsonCodec->encode(new Envelope($unscannedMessage));
        unset($row['headers'][DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestWithoutScanStamp::class]);
        $earlierJob = $driveQueueJsonCodec->decode($row)->getMessage();
        $this->assertInstanceOf(DriveIngestBlobMessage::class, $earlierJob);
        $this->assertTrue($earlierJob->isScanned, 'a job of an earlier release is scanned');
    }

    public function testAForgedShapeIsRefused(): void
    {
        $unscannedMessage = new DriveIngestBlobMessage(43, 'x.txt');
        $unscannedMessage->isScanned = false;
        $driveQueueJsonCodec = new DriveQueueJsonCodec();
        $row = $driveQueueJsonCodec->encode(new Envelope($unscannedMessage));
        $row['headers'][DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestWithoutScanStamp::class] = '{"isScanned":"no"}';
        $this->expectException(DriveQueueRowRefusedException::class);
        $driveQueueJsonCodec->decode($row);
    }

    public function testAnIngestOfAVersionNeverCarriesTheStamp(): void
    {
        $row = (new DriveQueueJsonCodec())->encode(new Envelope(new DriveIngestVersionMessage(44, false)));
        $this->assertArrayNotHasKey(DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestWithoutScanStamp::class, $row['headers'], 'a version keeps its own isScanned field');
    }
}

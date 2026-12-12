<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestDispatchStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DDD\Tests\CloudDriveServer\Support\Release210DriveQueueJsonCodec;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;

/**
 * The dispatch stamp of an ingest job across a rollout (review finding: it was a field of the schema, and the codec
 * refuses a row whose fields differ): rows of release 2.1.0 decode on this release, rows of this release decode on a
 * 2.1.0 consumer (it drops the stamp it does not know and runs the job as before).
 */
class DriveIngestDispatchStampCompatibilityTest extends TestCase
{
    public function testARowOfThisReleaseDecodesOnAConsumerOf210(): void
    {
        $driveIngestVersionMessage = new DriveIngestVersionMessage(41, true, 'wc-key', false);
        $driveIngestVersionMessage->ingestDispatchedAt = '2026-12-12 05:00:00';
        $newRow = (new DriveQueueJsonCodec())->encode(new Envelope($driveIngestVersionMessage));
        $this->assertArrayHasKey(DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestDispatchStamp::class, $newRow['headers'], 'the stamp travels as a header');
        $this->assertStringNotContainsString('ingestDispatchedAt', $newRow['body'], 'never as a field of the body');
        $oldConsumerMessage = (new Release210DriveQueueJsonCodec())->decode($newRow)->getMessage();
        $this->assertInstanceOf(DriveIngestVersionMessage::class, $oldConsumerMessage);
        $this->assertSame(41, $oldConsumerMessage->driveFileVersionId, 'a 2.1.0 consumer runs it');
    }

    public function testARowOf210DecodesOnThisRelease(): void
    {
        $oldRow = (new Release210DriveQueueJsonCodec())->encode(new Envelope(new DriveIngestVersionMessage(42, false, null, true)));
        $decodedEnvelope = (new DriveQueueJsonCodec())->decode($oldRow);
        $decodedMessage = $decodedEnvelope->getMessage();
        $this->assertInstanceOf(DriveIngestVersionMessage::class, $decodedMessage);
        $this->assertSame(42, $decodedMessage->driveFileVersionId);
        $this->assertNull($decodedMessage->ingestDispatchedAt, 'no stamp: its completion stamps as before');
        $this->assertNull($decodedEnvelope->last(DriveIngestDispatchStamp::class));
    }

    public function testTheStampRoundTripsSignedAndAForgedShapeIsRefused(): void
    {
        $driveIngestVersionMessage = new DriveIngestVersionMessage(43);
        $driveIngestVersionMessage->ingestDispatchedAt = '2026-12-12 05:00:01';
        $driveQueueSerializer = new DriveQueueSerializer();
        $decodedMessage = $driveQueueSerializer->decode($driveQueueSerializer->encode(new Envelope($driveIngestVersionMessage)))->getMessage();
        $this->assertSame('2026-12-12 05:00:01', $decodedMessage->ingestDispatchedAt);
        $driveQueueJsonCodec = new DriveQueueJsonCodec();
        $row = $driveQueueJsonCodec->encode(new Envelope($driveIngestVersionMessage));
        $row['headers'][DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DriveIngestDispatchStamp::class] = '{"ingestDispatchedAt":"yesterday"}';
        $this->expectException(DriveQueueRowRefusedException::class);
        $driveQueueJsonCodec->decode($row);
    }

    public function testAMalformedDispatchValueIsRefusedNotSentWithoutItsStamp(): void
    {
        // review finding: a value outside the pattern was dropped silently; the job then completed any dispatch
        $driveIngestVersionMessage = new DriveIngestVersionMessage(44);
        $driveIngestVersionMessage->ingestDispatchedAt = '2026-12-12T05:00:01Z';
        $this->expectException(\LogicException::class);
        (new DriveQueueJsonCodec())->encode(new Envelope($driveIngestVersionMessage));
    }
}

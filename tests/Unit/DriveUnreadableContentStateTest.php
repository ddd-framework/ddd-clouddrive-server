<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use PHPUnit\Framework\TestCase;

/**
 * `DriveContentGrantsService::buildUnreadableBlobReason()` and `findFileCardStateOfUnreadableBlob()`: the 404 message
 * and the card state of content people cannot read, both from the blob state, never with the scanner's words.
 */
class DriveUnreadableContentStateTest extends TestCase
{
    public function testTheReasonNamesTheOutcomeOfTheBlobState(): void
    {
        $this->assertSame('The file was blocked by the malware scan.', DriveContentGrantsService::buildUnreadableBlobReason(static::buildBlob(DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED, 'malware: Eicar-Signature FOUND')));
        $this->assertSame('The file was refused by the type rules of this space.', DriveContentGrantsService::buildUnreadableBlobReason(static::buildBlob(DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_TYPE_POLICY, 'type policy: a program')));
        $this->assertSame('The malware scan could not run yet; the file is scanned again shortly.', DriveContentGrantsService::buildUnreadableBlobReason(static::buildBlob(DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_REASON_CODE_SCAN_FAILED, 'scan failed: clamd unreachable')));
        $this->assertSame('The version is not released yet (it waits for its scan).', DriveContentGrantsService::buildUnreadableBlobReason(static::buildBlob(DriveBlob::STATE_PENDING, null, null)));
        $this->assertSame('The version is not released yet (it waits for its scan).', DriveContentGrantsService::buildUnreadableBlobReason(null));
    }

    public function testTheCardStateIsBlockedOnlyForABlockedBlob(): void
    {
        $this->assertSame(DriveContentGrantsService::CARD_STATE_BLOCKED, DriveContentGrantsService::findFileCardStateOfUnreadableBlob(static::buildBlob(DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED, null)));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_BLOCKED, DriveContentGrantsService::findFileCardStateOfUnreadableBlob(static::buildBlob(DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_TYPE_POLICY, null)));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_PENDING_SCAN, DriveContentGrantsService::findFileCardStateOfUnreadableBlob(static::buildBlob(DriveBlob::STATE_SCAN_FAILED, null, null)));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_PENDING_SCAN, DriveContentGrantsService::findFileCardStateOfUnreadableBlob(static::buildBlob(DriveBlob::STATE_PENDING, null, null)));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_PENDING_SCAN, DriveContentGrantsService::findFileCardStateOfUnreadableBlob(null));
    }

    protected static function buildBlob(string $state, ?string $stateReasonCode, ?string $stateReason): DriveBlob
    {
        $driveBlob = new DriveBlob();
        $driveBlob->state = $state;
        $driveBlob->stateReasonCode = $stateReasonCode;
        $driveBlob->stateReason = $stateReason;
        return $driveBlob;
    }
}

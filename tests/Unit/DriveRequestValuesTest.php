<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveFeedCursor;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceScopeKeysService;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use PHPUnit\Framework\TestCase;

/** Feed cursor, write fields, scope keys and the ids kept of an operation's answer */
class DriveRequestValuesTest extends TestCase
{
    public function testFeedCursor(): void
    {
        $this->assertSame('12:34', DriveFeedCursor::fromString('12:34')?->toString());
        $this->assertNull(DriveFeedCursor::fromString(null));
        $this->expectException(\Throwable::class);
        DriveFeedCursor::fromString('12;34');
    }

    public function testCopyOriginCountsOnlyForSystem(): void
    {
        $driveFileWriteFields = DriveFileWriteFields::fromRequestArray(['copiedFromNodeId' => 5, 'copiedFromVersionId' => 6, 'origin' => 'AGENT', 'isContentUntrusted' => false, 'isBulk' => true]);
        $userWrite = new DriveFileWrite();
        $userWrite->isContentUntrusted = true;
        $driveFileWriteFields->applyTo($userWrite, false);
        $this->assertNull($userWrite->copiedFromNodeId);
        $this->assertTrue($userWrite->isContentUntrusted, 'a caller never makes a write trusted');
        $this->assertTrue($userWrite->isBulk);
        $this->assertSame('AGENT', $userWrite->origin);
        $systemWrite = new DriveFileWrite();
        $driveFileWriteFields->applyTo($systemWrite, true);
        $this->assertSame(5, $systemWrite->copiedFromNodeId);
        $this->assertSame(6, $systemWrite->copiedFromVersionId);
    }

    public function testScopeKeysAreNormalized(): void
    {
        $this->assertSame(['a:1', 'b:2'], DriveSpaceScopeKeysService::normalizeScopeKeys([' b:2', 'a:1', 'a:1']));
        foreach ([['with space'], ['wild:*'], [str_repeat('x', 192)]] as $refusedKeys) {
            try {
                DriveSpaceScopeKeysService::normalizeScopeKeys($refusedKeys);
                $this->fail('accepted ' . json_encode($refusedKeys));
            } catch (\Throwable $throwable) {
                $this->assertNotSame('', $throwable->getMessage());
            }
        }
    }

    public function testOperationKeepsIdsNotImages(): void
    {
        $this->assertSame(['driveSpaceId' => 4], DriveRequestSubscriber::extractResultIds(DriveRoute::RESULT_SPACE, '{"driveSpace":{"id":4,"title":"x"}}'));
        $this->assertSame(['driveNodeId' => 9, 'isConflict' => true, 'conflictReason' => 'newer'], DriveRequestSubscriber::extractResultIds(DriveRoute::RESULT_NODE, '{"driveNode":{"id":9},"isConflict":true,"conflictReason":"newer"}'));
        $this->assertSame(['driveTransferId' => 3], DriveRequestSubscriber::extractResultIds(DriveRoute::RESULT_TRANSFER, '{"result":{"driveTransferId":3}}'));
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * E1 and C16 for a file that was never released (no current version): the 404 names why from the newest version's
 * blob (blocked by the malware scan, refused by the type rules, a scan run again, waiting for its scan), never the
 * scanner's words, and the card's state comes from the blob state, not from a message.
 */
class ContentGrantUnreleasedReasonsTest extends ServerApiTestCase
{
    protected int $driveSpaceId;

    /** @var array<string, mixed> */
    protected array $claims;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveSpaceId = (int)$this->createSpace('grant-reasons', ['grant-reasons'])['id'];
        $this->claims = static::writerClaims('account:1', ['grant-reasons']);
    }

    public function testAnInfectedFirstVersionIsBlockedNotWaitingForItsScan(): void
    {
        $nodeId = $this->uploadNeverReleasedFile('infected.txt', 'BLOCKED', 'SCAN_INFECTED', 'malware: Eicar-Signature FOUND');
        $error = $this->requestDownloadGrantError($nodeId);
        $this->assertSame('The file was blocked by the malware scan.', $error);
        $this->assertStringNotContainsString('Eicar', $error, 'the outcome only, never the scanner\'s words');
        $this->assertSame(DriveContentGrantsService::CARD_STATE_BLOCKED, $this->findCardState($nodeId));
    }

    public function testATypeRefusedFirstVersionNamesTheTypeRulesAndItsCardIsBlocked(): void
    {
        $nodeId = $this->uploadNeverReleasedFile('refused.txt', 'BLOCKED', 'TYPE_POLICY', 'type policy: a program');
        $this->assertSame('The file was refused by the type rules of this space.', $this->requestDownloadGrantError($nodeId));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_BLOCKED, $this->findCardState($nodeId), 'decided by the blob state, not by the word "blocked" in a message');
    }

    public function testAFailedScanIsRunAgainAndItsCardStaysPending(): void
    {
        $nodeId = $this->uploadNeverReleasedFile('failed.txt', 'SCAN_FAILED', 'SCAN_FAILED', 'scan failed: clamd unreachable');
        $error = $this->requestDownloadGrantError($nodeId);
        $this->assertSame('The malware scan could not run yet; the file is scanned again shortly.', $error);
        $this->assertStringNotContainsString('clamd', $error);
        $this->assertSame(DriveContentGrantsService::CARD_STATE_PENDING_SCAN, $this->findCardState($nodeId));
    }

    public function testAPendingFirstVersionStillWaitsForItsScan(): void
    {
        $nodeId = $this->uploadNeverReleasedFile('pending.txt', 'PENDING', null, null);
        $this->assertSame('The version is not released yet (it waits for its scan).', $this->requestDownloadGrantError($nodeId));
        $this->assertSame(DriveContentGrantsService::CARD_STATE_PENDING_SCAN, $this->findCardState($nodeId));
    }

    /** A file whose only version never left the scan: the node keeps no current version, its blob the given state */
    protected function uploadNeverReleasedFile(string $name, string $blobState, ?string $stateReasonCode, ?string $stateReason): int
    {
        $nodeId = (int)$this->uploadFile($this->driveSpaceId, $name, 'content of ' . $name, $this->claims)['driveNode']['id'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement(
            'UPDATE "DriveBlobs" SET "state" = ?, "stateReasonCode" = ?, "stateReason" = ? WHERE "id" = (SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT "latestVersionId" FROM "DriveNodes" WHERE "id" = ?))',
            [$blobState, $stateReasonCode, $stateReason, $nodeId]
        );
        $connection->executeStatement('UPDATE "DriveNodes" SET "currentVersionId" = NULL WHERE "id" = ?', [$nodeId]);
        EntityManagerFactory::getInstance()->clear();
        return $nodeId;
    }

    /** E1 for the file's current content: 404, the message of the answer */
    protected function requestDownloadGrantError(int $nodeId): string
    {
        $response = $this->callApi('GET', '/api/drive/nodes/' . $nodeId . '/content?purpose=DOWNLOAD', null, $this->claims);
        $this->assertSame(404, $response->getStatusCode(), (string)$response->getContent());
        return (string)(static::json($response)['error'] ?? '');
    }

    protected function findCardState(int $nodeId): ?string
    {
        $cards = static::elements(static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $nodeId]], $this->claims))['cards']);
        $this->assertCount(1, $cards);
        return $cards[0]['state'] ?? null;
    }
}

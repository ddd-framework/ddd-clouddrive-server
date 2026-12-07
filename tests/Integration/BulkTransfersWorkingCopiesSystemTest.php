<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\LimitReportingTestDriveMalwareScanner;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/** Routes G1-G5, H1-H4, I1-I19, J1, K6-K17, L1, L2 */
class BulkTransfersWorkingCopiesSystemTest extends ServerApiTestCase
{
    public function testBulkOperations(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Archive'], $writer, 'folder'))['driveNode'];
        $first = $this->uploadFile((int)$space['id'], 'a.txt', 'aaa', $writer)['driveNode'];
        $second = $this->uploadFile((int)$space['id'], 'b.txt', 'bbb', $writer)['driveNode'];
        $moved = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/move', ['driveNodeIds' => [$first['id'], $second['id'], 999999], 'targetFolderNodeId' => $folder['id']], $writer, 'bulk-move'));
        $this->assertSame(2, $moved['result']['processedCount']);
        $this->assertCount(1, static::elements($moved['result']['skipped']), 'an unknown node is skipped with its reason');
        $trashed = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/trash', ['driveNodeIds' => [$first['id'], $second['id']]], $writer, 'bulk-trash'));
        $this->assertSame(2, $trashed['result']['processedCount']);
        $restored = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/restore', ['driveNodeIds' => [$second['id']]], $writer, 'bulk-restore'));
        $this->assertSame(1, $restored['result']['processedCount']);
        $this->assertSame(403, $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/purge', ['driveNodeIds' => [$first['id']]], $writer, 'purge-writer')->getStatusCode(), 'G4 needs MANAGE');
        $purged = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/purge', ['driveNodeIds' => [$first['id']]], $manager, 'purge'));
        $this->assertSame(1, $purged['result']['processedCount']);
        $this->callApi('POST', '/api/drive/nodes/' . $second['id'] . '/trash', null, $writer, 'trash-b');
        $emptied = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/trash/empty', null, $manager, 'empty'));
        $this->assertSame(1, $emptied['result']['processedCount']);
        $this->assertFalse($emptied['result']['hasMore']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $second['id'], null, $writer)->getStatusCode());
    }

    public function testEveryBulkSkipCarriesItsReasonCode(): void
    {
        $space = $this->createSpace('library', ['library']);
        $manager = static::writerClaims('account:1', ['library'], ['MANAGE']);
        $spaceId = (int)$space['id'];
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/folders', ['name' => 'Akten'], $manager, 'codes-folder'))['driveNode'];
        $inner = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/folders', ['name' => 'Innen', 'parentNodeId' => $folder['id']], $manager, 'codes-inner'))['driveNode'];
        $file = $this->uploadFile($spaceId, 'a.txt', 'aaa', $manager, [], 'codes-a')['driveNode'];
        $twin = $this->uploadFile($spaceId, 'a.txt', 'bbb', $manager, ['folderNodeId' => $folder['id']], 'codes-twin')['driveNode'];

        $moved = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/move', ['driveNodeIds' => [$file['id'], 999999], 'targetFolderNodeId' => $folder['id']], $manager, 'codes-move'));
        $this->assertSame([$file['id'] => 'NAME_TAKEN', 999999 => 'NOT_FOUND'], static::findSkippedReasonCodes($moved), 'move: a taken name, an unknown node');
        $intoItself = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/move', ['driveNodeIds' => [$folder['id']], 'targetFolderNodeId' => $inner['id']], $manager, 'codes-move-2'));
        $this->assertSame([$folder['id'] => 'INTO_ITSELF'], static::findSkippedReasonCodes($intoItself));

        $this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/trash', ['driveNodeIds' => [$folder['id']]], $manager, 'codes-trash');
        $trashedAgain = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/trash', ['driveNodeIds' => [$folder['id']]], $manager, 'codes-trash-2'));
        $this->assertSame([$folder['id'] => 'TRASHED'], static::findSkippedReasonCodes($trashedAgain), 'trash: already in the trash');
        $movedTrashed = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/move', ['driveNodeIds' => [$folder['id']]], $manager, 'codes-move-3'));
        $this->assertSame([$folder['id'] => 'TRASHED'], static::findSkippedReasonCodes($movedTrashed), 'move: a node in the trash');
        $restored = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/restore', ['driveNodeIds' => [$file['id'], $twin['id']]], $manager, 'codes-restore'));
        $this->assertSame([$file['id'] => 'NOT_TRASHED', $twin['id'] => 'TRASHED_WITH_FOLDER'], static::findSkippedReasonCodes($restored));
        $purged = static::json($this->callApi('POST', '/api/drive/spaces/' . $spaceId . '/nodes/purge', ['driveNodeIds' => [$file['id'], $twin['id'], 999999]], $manager, 'codes-purge'));
        $this->assertSame([$file['id'] => 'NOT_TRASHED', $twin['id'] => 'TRASHED_WITH_FOLDER', 999999 => 'NOT_FOUND'], static::findSkippedReasonCodes($purged));
        foreach (static::elements($purged['result']['skipped']) as $skip) {
            $this->assertNotSame('', $skip['reason'], 'the readable reason stays beside the code');
        }
    }

    public function testTwoStepTransferLocksTheSourceUntilFinalized(): void
    {
        $source = $this->createSpace('world:1', ['worldFiles:1']);
        $target = $this->createSpace('world:2', ['worldFiles:2']);
        $claims = static::writerClaims('account:1', ['worldFiles:1', 'worldFiles:2'], ['WRITE']);
        $file = $this->uploadFile((int)$source['id'], 'move-me.txt', 'payload', $claims)['driveNode'];
        $preview = static::json($this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/nodes/transfer/preview', ['driveNodeIds' => [$file['id']], 'targetDriveSpaceId' => $target['id']], $claims));
        $this->assertSame(1, $preview['preview']['fileCount'] ?? null);
        $transfer = $this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/nodes/transfer', ['driveNodeIds' => [$file['id']], 'targetDriveSpaceId' => $target['id']], $claims, 'transfer-1');
        $this->assertSame(200, $transfer->getStatusCode(), (string)$transfer->getContent());
        $result = static::json($transfer)['result'];
        $this->assertSame('PREPARED', $result['state']);
        $locked = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/trash', null, $claims, 'trash-locked');
        $this->assertSame(409, $locked->getStatusCode());
        $this->assertSame('NODE_LOCKED_BY_TRANSFER', static::json($locked)['reasonCode'] ?? null);
        $this->assertSame('PREPARED', static::json($this->callApi('GET', '/api/drive/transfers/' . $result['driveTransferId'], null, $claims))['result']['state']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/transfers/' . $result['driveTransferId'], null, static::userClaims('account:9'))->getStatusCode());
        $finalized = static::json($this->callApi('POST', '/api/drive/transfers/' . $result['driveTransferId'] . '/finalize', null, $claims, 'finalize-1'));
        $this->assertSame('FINALIZED', $finalized['result']['state']);
        $this->assertSame('FINALIZED', static::json($this->callApi('POST', '/api/drive/transfers/' . $result['driveTransferId'] . '/finalize', null, $claims, 'finalize-2'))['result']['state'], 'repeatable');
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $file['id'], null, $claims)->getStatusCode(), 'the source is purged');
        $targetChildren = static::json($this->callApi('GET', '/api/drive/spaces/' . $target['id'] . '/children', null, $claims));
        $this->assertSame(['move-me.txt'], array_column(static::elements($targetChildren['driveNodes']), 'name'));
    }

    public function testWorkingCopyStageUploadCommitAndRestore(): void
    {
        $space = $this->createSpace('agentSpace:3', ['agentDrive:account:3']);
        $claims = static::writerClaims('account:3', ['agentDrive:account:3'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/sandbox-1', null, $claims, 'wc-1'))['driveWorkingCopy'];
        $this->assertSame((int)$workingCopy['id'], (int)static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/workingCopies/sandbox-1', null, $claims))['driveWorkingCopy']['id']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/workingCopies/none', null, $claims)->getStatusCode());
        $this->assertSame(403, $this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/workingCopies/sandbox-1', null, static::writerClaims('account:3', ['agentDrive:account:3'], ['READ']))->getStatusCode(), 'working copies need WRITE');
        $content = "print('hi')\n";
        $staged = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 'src/main.py', 'changeKind' => 'ADDED', 'sizeBytes' => strlen($content), 'sha256' => hash('sha256', $content), 'contentType' => 'text/x-python']]], $claims, 'stage-1');
        $this->assertSame(200, $staged->getStatusCode(), (string)$staged->getContent());
        $stagedUpload = static::elements(static::json($staged)['stagedUploads'])[0];
        $stagedBlob = $stagedUpload['stagedBlob'];
        $this->assertStringStartsWith('/drive-content/workingCopies/blobs/', (string)$stagedBlob['contentUrl']);
        $put = $this->callBytes('PUT', (string)$stagedBlob['contentUrl'], $content, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]);
        $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        $this->assertSame(403, $this->callBytes('PUT', (string)$stagedBlob['contentUrl'], $content, ['X-Drive-Token' => 'forged'])->getStatusCode());
        $complete = $this->callBytes('POST', (string)$stagedBlob['completeUrl'], null, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]);
        $this->assertSame('STAGED', static::json($complete)['driveBlob']['state'] ?? null, (string)$complete->getContent());
        $this->assertSame('STAGED', static::json($this->callBytes('POST', (string)$stagedBlob['completeUrl'], null, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]))['driveBlob']['state'], 'repeatable');
        $grant = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/restoreGrants', ['driveBlobId' => $stagedBlob['driveBlobId'], 'fileName' => 'main.py'], $claims))['grant'];
        $restoreRead = $this->callBytes('GET', (string)$grant['url'], null, ['X-Drive-Token' => (string)$grant['workingCopyToken']]);
        $this->assertSame(200, $restoreRead->getStatusCode());
        $this->assertSame($content, static::body($restoreRead));
        $this->assertSame(403, $this->callBytes('PUT', (string)$stagedBlob['contentUrl'], $content, ['X-Drive-Token' => (string)$grant['workingCopyToken']])->getStatusCode(), 'a READ_RESTORE token writes nothing');
        $entries = static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'] . '/entries', null, $claims));
        $this->assertSame(['src/main.py'], array_column(static::elements($entries['entries']), 'path'));
        $commit = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/commit', ['message' => 'first'], $claims, 'commit-1');
        $this->assertSame(200, $commit->getStatusCode(), (string)$commit->getContent());
        $this->assertCount(1, static::elements(static::json($commit)['result']['committedFiles']));
        $replay = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/commit', ['message' => 'first'], $claims, 'commit-1');
        $this->assertSame('true', $replay->headers->get('X-Drive-Operation-Replayed'));
        $this->assertCount(1, static::elements(static::json($replay)['result']['committedFiles']), 'a repeated commit answers its stored result, no conflict');
        $sequence = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/changeSequence', null, $claims))['spaceSeq'];
        $this->assertGreaterThan(0, $sequence);
        $this->assertSame(200, $this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'] . '/changes?after=0', null, $claims)->getStatusCode());
        $ownChanges = static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'] . '/ownChanges', null, $claims));
        $this->assertNotEmpty(static::elements($ownChanges['driveChangeEvents']));
        $acknowledged = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/acknowledge', ['toCursor' => $sequence], $claims, 'ack-1');
        $this->assertSame(200, $acknowledged->getStatusCode(), (string)$acknowledged->getContent());
        $marked = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/pullRequest', null, $claims, 'pull-1'));
        $this->assertTrue($marked['isPullRequested']);
        $this->assertTrue(static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'], null, $claims))['driveWorkingCopy']['isPullRequested']);
        $consumed = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/pullRequest?consume=true', null, $claims, 'pull-2'));
        $this->assertTrue($consumed['wasConsumed']);
        $baseMap = static::elements(static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'] . '/baseMap', null, $claims))['files']);
        $this->assertSame('RELEASED', $baseMap[0]['blobState'] ?? null, 'B5: blob facts on the working copy file');
        $this->assertNotEmpty($baseMap[0]['blobCreatedAt'] ?? null);
        $this->assertSame((int)$workingCopy['id'], (int)static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/newestWorkingCopy', null, $claims))['driveWorkingCopy']['id']);
    }

    public function testFeedSystemNodesAndExternalBlobs(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $file = $this->uploadFile((int)$space['id'], 'expiring.txt', 'tmp', $claims, ['expiresAt' => '2020-01-01T00:00:00Z'])['driveNode'];
        $expired = static::json($this->callApi('POST', '/api/drive/system/nodes/query', ['expiresBefore' => date('c')], static::systemClaims()));
        $this->assertSame([(int)$file['id']], array_map('intval', array_column(static::elements($expired['driveNodes']), 'id')));
        $purge = static::json($this->callApi('POST', '/api/drive/system/nodes/purge', ['driveNodeIds' => [$file['id'], $space['rootNodeId']]], static::systemClaims(), 'sys-purge'));
        $this->assertSame(1, $purge['result']['processedCount']);
        $this->assertCount(1, static::elements($purge['result']['skipped']), 'the root is never purged alone');
        $this->assertSame(0, (int)static::json($this->callApi('GET', '/api/drive/system/spaces/keys/library', null, static::systemClaims()))['driveSpace']['fileCount'], 'a live node\'s counters are given back');

        $feed = static::json($this->callApi('GET', '/api/drive/changes?limit=500', null, static::systemClaims()));
        $eventTypes = array_column(static::elements($feed['driveChangeEvents']), 'eventType');
        $this->assertContains('PURGED', $eventTypes);
        $this->assertNotContains('VIEWED', $eventTypes);
        $this->assertMatchesRegularExpression('/^\d+:\d+$/', (string)$feed['nextCursor']);
        $after = static::json($this->callApi('GET', '/api/drive/changes?after=' . rawurlencode((string)$feed['nextCursor']), null, static::systemClaims()));
        $this->assertCount(0, static::elements($after['driveChangeEvents']), 'nothing after the last cursor');
        $this->assertSame($feed['nextCursor'], $after['nextCursor']);
        $this->assertSame(400, $this->callApi('GET', '/api/drive/changes?after=bad', null, static::systemClaims())->getStatusCode());

        $external = $this->createSpace('external:drive:1', [], 'externalDrive');
        $this->assertSame('NOT_EXTERNAL_SPACE', static::json($this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/blobs', ['sizeBytes' => 3, 'fileName' => 'x.txt'], static::systemClaims(), 'k9-wrong'))['reasonCode'] ?? null);
        $reservation = static::json($this->callApi('POST', '/api/drive/system/spaces/' . $external['id'] . '/blobs', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'ext.txt'], static::systemClaims(), 'k9'))['reservation'];
        $this->assertSame(200, $this->callApi('POST', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/parts', [], static::systemClaims())->getStatusCode());
        $this->assertSame('EXTERNAL_SPACE_BLOB', static::json($this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/parts', [], static::systemClaims()))['reasonCode'] ?? null, 'SYSTEM resumes an EXTERNAL blob through K17');
        $this->assertSame(200, $this->callBytes('PUT', '/drive-content/uploads/content', 'ext', ['X-Drive-Token' => (string)$reservation['uploadToken']])->getStatusCode());
        $ingested = static::json($this->callApi('POST', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/ingest', ['fileName' => 'ext.txt'], static::systemClaims(), 'k11'));
        $this->assertSame('RELEASED', $ingested['driveBlob']['state']);
        $this->assertSame('RELEASED', static::json($this->callApi('GET', '/api/drive/system/blobs/' . $reservation['driveBlobId'], null, static::systemClaims()))['driveBlob']['state']);
        $this->assertSame('ext', static::body($this->callApi('GET', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/content', null, static::systemClaims())));
        $delivery = static::json($this->callApi('POST', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/deliveries', ['fileName' => 'ext.txt'], static::systemClaims()));
        $this->assertSame('ext', static::body($this->callBytes('GET', (string)$delivery['url'])));
        $copy = static::json($this->callApi('POST', '/api/drive/system/blobs/' . $reservation['driveBlobId'] . '/copies', ['targetDriveSpaceId' => $space['id']], static::systemClaims(), 'k15'))['reservation'];
        $written = $this->callApi('POST', '/api/drive/uploads/' . $copy['driveBlobId'] . '/complete', ['name' => 'from-external.txt'], $claims, 'k15-complete');
        $this->assertSame(200, $written->getStatusCode(), (string)$written->getContent());
        $this->assertSame('BLOB_IN_USE', static::json($this->callApi('DELETE', '/api/drive/system/blobs/' . $copy['driveBlobId'], null, static::systemClaims(), 'k16-used'))['reasonCode'] ?? null);
        $this->assertSame('PURGING', static::json($this->callApi('DELETE', '/api/drive/system/blobs/' . $reservation['driveBlobId'], null, static::systemClaims(), 'k16'))['driveBlob']['state']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/system/blobs/' . $reservation['driveBlobId'], null, static::systemClaims())->getStatusCode());
        $this->assertSame(400, $this->callApi('POST', '/api/drive/system/blobs/' . $copy['driveBlobId'] . '/rendition', ['fileName' => 'x.txt'], static::systemClaims())->getStatusCode(), 'a text file has no rendition');

        $status = static::json($this->callApi('GET', '/api/drive/system/status', null, static::systemClaims()));
        $this->assertSame(LimitReportingTestDriveMalwareScanner::SCANNER_NAME, $status['scannerName']);
        $settings = static::json($this->callApi('GET', '/api/drive/settings', null, $claims));
        $this->assertGreaterThan(0, $settings['partBytes']);
        $this->assertContains('agentSpace', array_column(static::elements($settings['spaceKinds']), 'kind'));
    }

    /**
     * The reason codes of a bulk answer's skipped nodes, node id => code
     *
     * @param array<string, mixed> $answer
     * @return string[]
     */
    protected static function findSkippedReasonCodes(array $answer): array
    {
        return array_column(static::elements($answer['result']['skipped']), 'reasonCode', 'driveNodeId');
    }
}

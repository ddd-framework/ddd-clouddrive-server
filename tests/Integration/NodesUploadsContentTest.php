<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/** Routes C1-C17, D1-D5, E1-E4, F1-F8 */
class NodesUploadsContentTest extends ServerApiTestCase
{
    public function testUploadWriteReadAndDeliver(): void
    {
        $space = $this->createSpace('agentSpace:7', ['agentDrive:account:7']);
        $claims = static::writerClaims('account:7', ['agentDrive:account:7']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Reports'], $claims, 'folder-1'));
        $this->assertSame('Reports', $folder['driveNode']['name']);
        $uploaded = $this->uploadFile((int)$space['id'], 'note.txt', 'hello drive', $claims, ['folderNodeId' => $folder['driveNode']['id'], 'fileWrite' => ['origin' => 'AGENT', 'copiedFromNodeId' => 99]]);
        $node = $uploaded['driveNode'];
        $this->assertSame('note.txt', $node['name']);
        $this->assertNotNull($node['currentVersionId'] ?? null, 'the synchronous ingest released the version');
        $this->assertArrayNotHasKey('copiedFromNodeId', array_filter($node, static fn($value) => $value !== null), 'a USER cannot forge a copy origin');
        $this->assertSame('account:7', $node['createdByPrincipalKey'] ?? null);

        $children = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/children?folderNodeId=' . $folder['driveNode']['id'], null, $claims));
        $this->assertSame(['note.txt'], array_column(static::elements($children['driveNodes']), 'name'));
        $this->assertSame((int)$node['id'], (int)static::json($this->callApi('GET', '/api/drive/nodes/' . $node['id'], null, $claims))['driveNode']['id']);
        $versions = static::json($this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/versions', null, $claims));
        $this->assertCount(1, static::elements($versions['items']));

        $bytes = $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes?recordsAgentRead=true', null, $claims);
        $this->assertSame(200, $bytes->getStatusCode());
        $this->assertSame('hello drive', $bytes->getContent());
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes?maxBytes=3', null, $claims)->getStatusCode());

        $grant = static::json($this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/content?purpose=DOWNLOAD', null, $claims));
        $this->assertSame('', (string)($grant['grant']['url'] ?? ''), 'E1 answers no URL: the client mints its own');
        $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'purpose' => 'DOWNLOAD'], $claims));
        $this->assertStringStartsWith('/drive-content/deliveries?token=', $delivery['url']);
        $stream = $this->callBytes('GET', $delivery['url']);
        $this->assertSame(200, $stream->getStatusCode());
        $this->assertSame('hello drive', static::body($stream));
        $this->assertSame('no-referrer', $stream->headers->get('Referrer-Policy'));
        $this->assertSame(403, $this->callBytes('GET', '/drive-content/deliveries?token=forged.token')->getStatusCode());
        $this->assertSame(404, $this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id']], static::userClaims('account:8'))->getStatusCode(), 'E3 checks the reader');

        $states = static::json($this->callApi('POST', '/api/drive/versions/query', ['driveFileVersionIds' => [(int)$node['currentVersionId']]], $claims));
        $this->assertSame('RELEASED', static::elements($states['items'])[0]['blobState']);
        $this->assertCount(0, static::elements(static::json($this->callApi('POST', '/api/drive/versions/query', ['driveFileVersionIds' => [(int)$node['currentVersionId']]], static::userClaims('account:8')))['items'] ?? []));

        $history = static::json($this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/events', null, $claims));
        $this->assertContains('READ_BY_AGENT', array_column(static::elements($history['items']), 'eventType'));
        $this->assertSame('', implode('', array_filter(array_column(static::elements($history['items']), 'actorName'))), 'names are the client\'s');
    }

    public function testFolderPathsMovesMetadataTrashAndRestore(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library']);
        $deep = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => 'a/b/c'], $claims, 'path-abc'));
        $this->assertSame('c', $deep['driveNode']['name']);
        $again = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => '/a/b/c/'], $claims, 'path-abc-2'));
        $this->assertSame($deep['driveNode']['id'], $again['driveNode']['id']);
        $this->assertSame(400, $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => implode('/', array_fill(0, 65, 'x'))], $claims, 'path-deep')->getStatusCode());
        $file = $this->uploadFile((int)$space['id'], 'plan.txt', 'v1', $claims)['driveNode'];
        $this->assertSame('plan (2).txt', static::json($this->callApi('GET', '/api/drive/nodes/' . $space['rootNodeId'] . '/freeName?name=plan.txt', null, $claims))['name']);
        $moved = static::json($this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/move', ['targetFolderNodeId' => $deep['driveNode']['id'], 'name' => 'plan-final.txt'], $claims, 'move-1'));
        $this->assertSame('plan-final.txt', $moved['driveNode']['name']);
        $this->assertSame('a/b/c/plan-final.txt', ltrim((string)$moved['path'], '/'));
        $tagged = static::json($this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/metadata', ['tags' => ['q4'], 'description' => 'final'], $claims, 'meta-1'));
        $this->assertStringContainsString('q4', (string)json_encode($tagged['driveNode']['tags']));
        $hostEvent = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/hostEvents', ['eventType' => 'LINKED', 'detail' => 'world 3'], $claims, 'host-1');
        $this->assertSame(200, $hostEvent->getStatusCode(), (string)$hostEvent->getContent());
        $this->assertSame(400, $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/hostEvents', ['eventType' => 'TRASHED'], $claims, 'host-2')->getStatusCode(), 'a drive type is no host type');
        $trashed = static::json($this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/trash', null, $claims, 'trash-1'));
        $this->assertNotNull($trashed['driveNode']['trashedAt'] ?? null);
        $this->assertSame([(int)$file['id']], array_map('intval', array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/trash', null, $claims))['driveNodes']), 'id')));
        $restored = static::json($this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/restore', null, $claims, 'restore-1'));
        $this->assertNull($restored['driveNode']['trashedAt'] ?? null);
        $folders = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/folders', null, $claims));
        $this->assertCount(4, static::elements($folders['items']), 'root, a, b, c');
        $search = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?query=plan', null, $claims));
        $this->assertSame(['plan-final.txt'], array_column(static::elements($search['driveNodes']), 'name'));
        $across = $this->callApi('GET', '/api/drive/search?query=plan', null, $claims);
        $this->assertSame(200, $across->getStatusCode(), (string)$across->getContent());
        $resolved = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/resolve?path=' . rawurlencode('a/b/c/plan-final.txt'), null, $claims));
        $this->assertSame((int)$file['id'], (int)$resolved['item']['id']);
        $cards = static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $file['id'], 'drive/999999']], $claims));
        $this->assertCount(1, static::elements($cards['cards']));
        $card = static::elements($cards['cards'])[0];
        $this->assertSame((int)$resolved['item']['parentNodeId'], (int)$card['parentNodeId'], 'the card names the folder the file sits in');
    }

    public function testVersionsConflictsReplayCopyAndCancel(): void
    {
        $space = $this->createSpace('library', ['library']);
        $target = $this->createSpace('world:5', ['worldFiles:5']);
        $claims = static::writerClaims('account:1', ['library', 'worldFiles:5']);
        $first = $this->uploadFile((int)$space['id'], 'doc.txt', 'one', $claims)['driveNode'];
        $second = $this->uploadFile((int)$space['id'], 'doc.txt', 'two', $claims, ['expectedLatestVersionId' => $first['latestVersionId']], 'second')['driveNode'];
        $this->assertNotSame($first['latestVersionId'], $second['latestVersionId']);
        $stale = $this->uploadFile((int)$space['id'], 'doc.txt', 'three', $claims, ['expectedLatestVersionId' => $first['latestVersionId']], 'stale');
        $this->assertTrue($stale['isConflict'] ?? false, 'a newer version is a conflict in a 200');
        $restored = $this->callApi('POST', '/api/drive/nodes/' . $first['id'] . '/versions/' . $first['latestVersionId'] . '/restore', null, $claims, 'restore-v1');
        $this->assertSame(200, $restored->getStatusCode(), (string)$restored->getContent());
        $this->assertSame('one', $this->callApi('GET', '/api/drive/nodes/' . $first['id'] . '/bytes', null, $claims)->getContent());

        $replay = $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'doc.txt'], $claims, 'up-reserve-doc.txt');
        $this->assertSame('true', $replay->headers->get('X-Drive-Operation-Replayed'));
        $this->assertSame((int)$first['latestVersionId'] > 0, (int)(static::json($replay)['reservation']['driveBlobId'] ?? 0) > 0, 'the replay answers the reserved blob again');
        $openReservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 4, 'contentType' => 'text/plain', 'fileName' => 'open.txt'], $claims, 'open-reserve'))['reservation'];
        $openReplay = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 4, 'contentType' => 'text/plain', 'fileName' => 'open.txt'], $claims, 'open-reserve'))['reservation'];
        $this->assertSame($openReservation['driveBlobId'], $openReplay['driveBlobId']);
        $this->assertNotEmpty($openReplay['uploadToken'] ?? null, 'a replayed open reservation carries a fresh upload token');

        $sha256 = hash('sha256', 'one');
        $released = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/releasedBlobs/' . $sha256, null, $claims));
        $this->assertSame($sha256, $released['driveBlob']['sha256']);
        $copy = $this->callApi('POST', '/api/drive/spaces/' . $target['id'] . '/copies', ['sourceDriveNodeId' => $first['id'], 'targetFolderPath' => 'inbox', 'fileWrite' => ['copiedFromNodeId' => 1]], $claims, 'copy-1');
        $this->assertSame(200, $copy->getStatusCode(), (string)$copy->getContent());
        $copied = static::json($copy)['driveNode'];
        $this->assertSame((int)$first['id'], (int)$copied['copiedFromNodeId'], 'F7 sets the copy origin from the source');
        $this->assertSame((int)$target['id'], (int)$copied['driveSpaceId']);

        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 10, 'contentType' => 'text/plain', 'fileName' => 'gone.txt'], $claims, 'cancel-reserve'))['reservation'];
        $cancel = static::json($this->callApi('DELETE', '/api/drive/uploads/' . $reservation['driveBlobId'], null, $claims, 'cancel-1'));
        $this->assertSame(['FAILED', 10], [$cancel['state'], $cancel['releasedBytes']]);
        $this->assertSame('FAILED', static::json($this->callApi('DELETE', '/api/drive/uploads/' . $reservation['driveBlobId'], null, $claims, 'cancel-2'))['state'], 'repeatable');
        $this->assertSame(403, $this->callBytes('PUT', '/drive-content/uploads/content', '0123456789', ['X-Drive-Token' => (string)$reservation['uploadToken']])->getStatusCode(), 'a cancelled upload takes no bytes');
        $this->assertSame(400, $this->callApi('DELETE', '/api/drive/uploads/' . $released['driveBlob']['id'], null, $claims, 'cancel-3')->getStatusCode());
    }
}

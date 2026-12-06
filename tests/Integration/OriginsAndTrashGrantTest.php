<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The origins of a file on its list item (node and shown version; null on folders), the `origin` filter of C1 and C3
 * (400 on an unknown value, flat file list when recursive, folders kept in a folder listing), the origins of trash
 * entries, the origins the write paths set (G6 copy, a checked `fileWrite.origin`), and the scope grant's
 * `canEmptyTrash`: WRITE plus the flag empties and purges the trash without opening anything else of MANAGE.
 */
class OriginsAndTrashGrantTest extends ServerApiTestCase
{
    protected int $driveSpaceId;

    /** @var array<string, mixed> */
    protected array $writerClaims;

    /** @var array<string, int> name => node id */
    protected array $nodeIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveSpaceId = (int)$this->createSpace('origins-' . bin2hex(random_bytes(4)), ['origins'])['id'];
        $this->writerClaims = static::writerClaims('account:3', ['origins'], ['WRITE']);
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => 'Reports'], $this->writerClaims, 'origins-folder'));
        $this->nodeIds['Reports'] = (int)$folder['driveNode']['id'];
        $this->nodeIds['upload.txt'] = (int)$this->uploadFile($this->driveSpaceId, 'upload.txt', 'by a person', $this->writerClaims, [], 'o1')['driveNode']['id'];
        $this->nodeIds['agent.txt'] = (int)$this->uploadFile($this->driveSpaceId, 'agent.txt', 'by an agent', $this->writerClaims, ['fileWrite' => ['origin' => 'AGENT']], 'o2')['driveNode']['id'];
        $this->nodeIds['deep.txt'] = (int)$this->uploadFile($this->driveSpaceId, 'deep.txt', 'deep agent', $this->writerClaims, ['folderNodeId' => $this->nodeIds['Reports'], 'fileWrite' => ['origin' => 'AGENT']], 'o3')['driveNode']['id'];
        // an agent writes a new version of the person's upload: the file stays UPLOAD, its shown version is AGENT
        $this->uploadFile($this->driveSpaceId, 'upload.txt', 'edited by an agent', $this->writerClaims, ['replaceExisting' => true, 'fileWrite' => ['origin' => 'AGENT']], 'o4');
    }

    /** @return array<string, array<string, mixed>> items by name */
    protected function itemsOf(string $route, string $query): array
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/' . $route . '?' . $query, null, $this->writerClaims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $items = [];
        foreach (static::elements(static::json($response)['items']) as $item) {
            $items[$item['name']] = $item;
        }
        ksort($items);
        return $items;
    }

    public function testListItemsCarryTheOriginOfTheFileAndOfItsShownVersion(): void
    {
        $items = $this->itemsOf('children', 'recursive=1&limit=100');
        $this->assertSame(['UPLOAD', 'AGENT'], [$items['upload.txt']['origin'], $items['upload.txt']['currentVersionOrigin']], 'the node keeps its first origin');
        $this->assertSame(['AGENT', 'AGENT'], [$items['agent.txt']['origin'], $items['agent.txt']['currentVersionOrigin']]);
        $this->assertNull($items['Reports']['origin'] ?? null, 'a folder has no origin');
        $this->assertNull($items['Reports']['currentVersionOrigin'] ?? null);
        $plainItems = $this->itemsOf('children', 'limit=100');
        $this->assertSame('AGENT', $plainItems['agent.txt']['origin'], 'the plain folder listing carries it too');
        $searchItems = $this->itemsOf('search', 'query=agent');
        $this->assertSame('AGENT', $searchItems['agent.txt']['origin']);
        $detail = static::json($this->callApi('GET', '/api/drive/nodes/' . $this->nodeIds['upload.txt'], null, $this->writerClaims));
        $this->assertSame(['UPLOAD', 'AGENT'], [$detail['item']['origin'], $detail['item']['currentVersionOrigin']], 'the node detail carries it on its item');
    }

    public function testTheOriginFilterMatchesTheNodesOrigin(): void
    {
        $this->assertSame(['agent.txt', 'deep.txt'], array_keys($this->itemsOf('children', 'recursive=1&origin=AGENT&limit=100')), 'a recursive list: files only');
        $this->assertSame(['Reports', 'agent.txt'], array_keys($this->itemsOf('children', 'origin=agent&limit=100')), 'a folder listing keeps its folders; any case');
        $this->assertSame(['agent.txt', 'deep.txt', 'upload.txt'], array_keys($this->itemsOf('children', 'recursive=1&origin=AGENT,UPLOAD&limit=100')));
        $this->assertSame(['upload.txt'], array_keys($this->itemsOf('children', 'recursive=1&origin=UPLOAD&limit=100')), 'the node origin, not the shown version\'s');
        $this->assertSame(['deep.txt'], array_keys($this->itemsOf('search', 'query=deep&origin=AGENT')));
        $this->assertSame([], $this->itemsOf('search', 'query=upload&origin=AGENT'));
        $this->assertSame(['agent.txt'], array_keys($this->itemsOf('children', 'recursive=1&origin=AGENT&query=agent&orderBy=name&limit=100')), 'with a name and an order');
        $firstPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?recursive=1&origin=AGENT&limit=1', null, $this->writerClaims));
        $this->assertCount(1, static::elements($firstPage['items']));
        $this->assertNotNull($firstPage['nextCursor'] ?? null, 'pages as without the filter');
        $secondPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?recursive=1&origin=AGENT&limit=1&cursor=' . rawurlencode((string)$firstPage['nextCursor']), null, $this->writerClaims));
        $this->assertSame(['deep.txt'], array_column(static::elements($secondPage['items']), 'name'));
        $this->assertNull($firstPage['approximateTotalCount'] ?? null, 'a filtered list carries no count, as every filter');
        foreach (['children?origin=ROBOT', 'search?query=a&origin=AGENT,ROBOT'] as $route) {
            $refused = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/' . $route, null, $this->writerClaims);
            $this->assertSame(400, $refused->getStatusCode(), $route);
        }
    }

    public function testWritePathsSetAKnownOrigin(): void
    {
        $copied = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/nodes/copy', ['driveNodeIds' => [$this->nodeIds['agent.txt']], 'targetFolderNodeId' => $this->nodeIds['Reports']], $this->writerClaims, 'origins-copy'));
        $this->assertSame(1, $copied['result']['processedCount'] ?? null, json_encode($copied));
        $reportItems = $this->itemsOf('children', 'folderNodeId=' . $this->nodeIds['Reports'] . '&limit=100');
        $copies = array_values(array_filter($reportItems, static fn(array $item): bool => $item['name'] !== 'deep.txt'));
        $this->assertSame(['COPY', 'COPY'], [$copies[0]['origin'], $copies[0]['currentVersionOrigin']], 'G6 writes COPY, not UPLOAD');
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'x.txt'], $this->writerClaims, 'origins-bad-reserve'))['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $this->callBytes('PUT', '/drive-content/uploads/content', 'xyz', ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
        }
        $unknownOrigin = $this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'x.txt', 'fileWrite' => ['origin' => 'ROBOT']], $this->writerClaims, 'origins-bad-complete');
        $this->assertSame(400, $unknownOrigin->getStatusCode(), 'an origin outside the five is refused');
    }

    public function testTrashEntriesCarryTheOriginsAndTheGrantEmptiesWithoutManage(): void
    {
        foreach (['agent.txt', 'Reports'] as $name) {
            $trashed = $this->callApi('POST', '/api/drive/nodes/' . $this->nodeIds[$name] . '/trash', null, $this->writerClaims, 'origins-trash-' . $name);
            $this->assertSame(200, $trashed->getStatusCode(), (string)$trashed->getContent());
        }
        $emptyingClaims = static::userClaims('account:4', [['scopeKeys' => ['origins'], 'rights' => ['READ', 'WRITE'], 'canEmptyTrash' => true]]);
        $overview = static::json($this->callApi('GET', '/api/drive/trash?driveSpaceId=' . $this->driveSpaceId, null, $emptyingClaims));
        $entries = [];
        foreach (static::elements($overview['entries']) as $entry) {
            $entries[$entry['name']] = $entry;
        }
        $this->assertSame(['AGENT', 'AGENT'], [$entries['agent.txt']['origin'], $entries['agent.txt']['currentVersionOrigin']]);
        $this->assertNull($entries['Reports']['origin'] ?? null);
        $this->assertTrue($entries['agent.txt']['canPurge'], 'WRITE plus the grant purges, whoever trashed it');
        $this->assertTrue(static::elements($overview['areas'])[0]['canEmpty']);
        $writerOverview = static::json($this->callApi('GET', '/api/drive/trash?driveSpaceId=' . $this->driveSpaceId, null, $this->writerClaims));
        $this->assertFalse(static::elements($writerOverview['areas'])[0]['canEmpty'], 'WRITE alone: as before');
        $space = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId, null, $emptyingClaims));
        $this->assertSame([false, true], [$space['item']['canManage'], $space['item']['canEmptyTrash']]);

        // what the grant opens: G4, G5; what it does not: settings
        $this->assertSame(403, $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/trash/empty', null, $this->writerClaims, 'origins-empty-writer')->getStatusCode());
        $settings = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/settings', ['quotaBytes' => 1000], $emptyingClaims, 'origins-settings');
        $this->assertSame(403, $settings->getStatusCode(), 'the grant opens nothing else of MANAGE');
        $purged = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/nodes/purge', ['driveNodeIds' => [$this->nodeIds['agent.txt']]], $emptyingClaims, 'origins-purge');
        $this->assertSame(200, $purged->getStatusCode(), (string)$purged->getContent());
        $this->assertSame(1, static::json($purged)['result']['processedCount']);
        $emptied = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/trash/empty', null, $emptyingClaims, 'origins-empty');
        $this->assertSame(200, $emptied->getStatusCode(), (string)$emptied->getContent());
        $this->assertSame([], static::elements(static::json($this->callApi('GET', '/api/drive/trash?driveSpaceId=' . $this->driveSpaceId, null, $emptyingClaims))['entries']));
    }
}

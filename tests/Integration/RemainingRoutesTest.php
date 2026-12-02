<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/** Routes D3, E2, F4 (multipart), I9, K8 */
class RemainingRoutesTest extends ServerApiTestCase
{
    public function testMultipartUploadRescanAndRendition(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $partBytes = 16 * 1024 * 1024;
        $content = str_repeat('a', $partBytes) . str_repeat('b', 1024 * 1024);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => strlen($content), 'contentType' => 'text/plain', 'fileName' => 'big.txt'], $claims, 'big-reserve'))['reservation'];
        $this->assertSame('/drive-content/uploads/parts', $reservation['partUploadUrlPrefix'] ?? null, 'above singlePartMaxBytes the upload goes in parts');
        foreach ([1 => substr($content, 0, $partBytes), 2 => substr($content, $partBytes)] as $partNumber => $partContent) {
            $part = $this->callBytes('PUT', '/drive-content/uploads/parts/' . $partNumber, $partContent, ['X-Drive-Token' => (string)$reservation['uploadToken']]);
            $this->assertSame(200, $part->getStatusCode(), (string)$part->getContent());
            $this->assertSame($partNumber, static::json($part)['partNumber']);
        }
        $resumed = static::json($this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/parts', [], $claims));
        $this->assertNotEmpty($resumed['reservation']['uploadToken'] ?? null, 'F2 answers a fresh upload token');
        $node = static::json($this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'big.txt'], $claims, 'big-complete'))['driveNode'];
        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims)->getStatusCode(), 'D4 reads at most maxBytesRead (16 MiB)');
        $delivery = static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id']], $claims));
        $this->assertSame(hash('sha256', $content), hash('sha256', static::body($this->callBytes('GET', (string)$delivery['url']))));
        $rescan = $this->callApi('POST', '/api/drive/versions/' . $node['currentVersionId'] . '/rescan', null, $claims, 'rescan-1');
        $this->assertSame(200, $rescan->getStatusCode(), (string)$rescan->getContent());
        $this->assertSame('RELEASED', static::json($rescan)['state']);
        $this->assertSame(400, $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/rendition', null, $claims)->getStatusCode(), 'a text file has no PDF rendition');
    }

    public function testDiscardAndErase(): void
    {
        $space = $this->createSpace('agentSpace:4', ['agentDrive:account:4']);
        $claims = static::writerClaims('account:4', ['agentDrive:account:4'], ['WRITE']);
        $this->uploadFile((int)$space['id'], 'keep.txt', 'k', $claims);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 'tmp.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 1, 'sha256' => hash('sha256', 'x')]]], $claims, 'stage');
        $discarded = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/discard', ['paths' => ['tmp.txt']], $claims, 'discard');
        $this->assertSame(200, $discarded->getStatusCode(), (string)$discarded->getContent());
        $this->assertCount(0, static::elements(static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopy['id'] . '/entries', null, $claims))['entries']));
        $erase = $this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/erase', null, static::systemClaims(), 'erase');
        $this->assertSame(200, $erase->getStatusCode(), (string)$erase->getContent());
        $this->assertSame('agentSpace:4', static::json($erase)['spaceKey']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/system/spaces/keys/agentSpace%3A4', null, static::systemClaims())->getStatusCode());
        $feed = static::json($this->callApi('GET', '/api/drive/changes?limit=5000', null, static::systemClaims()));
        $this->assertContains('SPACE_ERASED', array_column(static::elements($feed['driveChangeEvents']), 'eventType'), 'SPACE_ERASED stays in the feed');
    }
}

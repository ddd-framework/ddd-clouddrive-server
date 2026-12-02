<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The activity of a node reaches its history on PostgreSQL: a download through E3/E4 shows as DOWNLOADED with the
 * client's IP, a host event through C15 on the root folder shows with its detail. Both are written through the
 * server's activity service (the client's set names a service it does not ship) into a table PostgreSQL lists quoted.
 */
class ActivityHistoryTest extends ServerApiTestCase
{
    public function testADownloadAndAHostEventShowInTheHistory(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library']);
        $node = $this->uploadFile((int)$space['id'], 'report.txt', 'quarter figures', $claims)['driveNode'];
        $url = (string)static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'purpose' => 'DOWNLOAD'], $claims))['url'];
        $this->assertSame('quarter figures', static::body($this->callBytes('GET', $url)));

        $hostEvent = static::json($this->callApi('POST', '/api/drive/nodes/' . $space['rootNodeId'] . '/hostEvents', ['eventType' => 'AREA_SETTINGS_CHANGED', 'detail' => 'writes off'], $claims, 'host-area-1'));
        $this->assertSame('AREA_SETTINGS_CHANGED', $hostEvent['item']['eventType'] ?? null, 'C15 answers the recorded event');

        $rootHistory = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $space['rootNodeId'] . '/events', null, $claims))['items']);
        $this->assertSame(['AREA_SETTINGS_CHANGED'], array_column($rootHistory, 'eventType'));
        $this->assertSame('writes off', $rootHistory[0]['detail'] ?? null);

        $fileHistory = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/events', null, $claims))['items']);
        $downloads = array_values(array_filter($fileHistory, static fn(array $item): bool => ($item['eventType'] ?? '') === 'DOWNLOADED'));
        $this->assertCount(1, $downloads, 'the download is in the file\'s history: ' . json_encode(array_column($fileHistory, 'eventType')));
        $this->assertNotEmpty($downloads[0]['clientIp'] ?? null, 'with the client\'s IP');
    }
}

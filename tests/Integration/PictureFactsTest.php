<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * Picture facts (docs/api.md 4.10): the ingest measures width, height and the AI mark of a released picture once; the
 * node carries those of its newest version (write, release, version restore, copies), the list items the AI mark.
 */
class PictureFactsTest extends ServerApiTestCase
{
    public function testTheNodeCarriesThePictureFactsOfItsNewestVersion(): void
    {
        $space = $this->createSpace('pictures', ['pictures']);
        $claims = static::writerClaims('account:3', ['pictures']);

        $first = $this->uploadFile((int)$space['id'], 'cover.png', DrivePictureFixtures::buildPng(12, 7, AIImageKind::GENERATED), $claims)['driveNode'];
        $this->assertNotNull($first['currentVersionId'] ?? null, 'released');
        $this->assertSame('image/png', $first['contentType'] ?? null);
        $node = $this->readNode((int)$first['id'], $claims);
        $this->assertSame([12, 7, AIImageKind::GENERATED], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);

        $children = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/children', null, $claims));
        $items = array_column(static::elements($children['items'] ?? null), null, 'name');
        $this->assertSame(AIImageKind::GENERATED, $items['cover.png']['aiImageKind'] ?? null, 'the list item shows the AI mark');
        $cards = static::json($this->callApi('POST', '/api/drive/cards', ['references' => ['drive/' . $first['id']]], $claims));
        $this->assertSame(AIImageKind::GENERATED, static::elements($cards['cards'])[0]['aiImageKind'] ?? null, 'the card shows the AI mark');

        // a new version without a mark: the node follows the newest version
        $this->uploadFile((int)$space['id'], 'cover.png', DrivePictureFixtures::buildPng(30, 20), $claims, ['expectedLatestVersionId' => $first['latestVersionId']], 'second');
        $node = $this->readNode((int)$first['id'], $claims);
        $this->assertSame([30, 20, null], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);

        // a version restore brings the first version's facts back with its blob
        $restored = $this->callApi('POST', '/api/drive/nodes/' . $first['id'] . '/versions/' . $first['latestVersionId'] . '/restore', null, $claims, 'restore-cover');
        $this->assertSame(200, $restored->getStatusCode(), (string)$restored->getContent());
        $node = $this->readNode((int)$first['id'], $claims);
        $this->assertSame([12, 7, AIImageKind::GENERATED], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);

        // a file that is no picture has none
        $text = $this->uploadFile((int)$space['id'], 'notes.txt', 'no picture', $claims)['driveNode'];
        $node = $this->readNode((int)$text['id'], $claims);
        $this->assertSame([null, null, null], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);
    }

    public function testCopiesCarryThePictureFacts(): void
    {
        $source = $this->createSpace('pictures-source', ['pictures-source']);
        $target = $this->createSpace('pictures-target', ['pictures-target']);
        $claims = static::writerClaims('account:4', ['pictures-source', 'pictures-target']);
        $picture = $this->uploadFile((int)$source['id'], 'edited.png', DrivePictureFixtures::buildPng(9, 4, AIImageKind::EDITED), $claims)['driveNode'];

        // G6 in the same space shares the released blob, into another space the copy is ingested there
        $sameSpace = $this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/nodes/copy', ['driveNodeIds' => [(int)$picture['id']]], $claims, 'copy-same');
        $this->assertSame(200, $sameSpace->getStatusCode(), (string)$sameSpace->getContent());
        $otherSpace = $this->callApi('POST', '/api/drive/spaces/' . $source['id'] . '/nodes/copy', ['driveNodeIds' => [(int)$picture['id']], 'targetDriveSpaceId' => (int)$target['id']], $claims, 'copy-other');
        $this->assertSame(200, $otherSpace->getStatusCode(), (string)$otherSpace->getContent());
        foreach ([static::json($sameSpace)['result'], static::json($otherSpace)['result']] as $result) {
            $copiedNodeId = (int)(static::elements($result['items'] ?? null)[0]['driveNodeId'] ?? 0);
            $this->assertGreaterThan(0, $copiedNodeId);
            $node = $this->readNode($copiedNodeId, $claims);
            $this->assertSame([9, 4, AIImageKind::EDITED], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);
        }

        // F7 into another space
        $copy = $this->callApi('POST', '/api/drive/spaces/' . $target['id'] . '/copies', ['sourceDriveNodeId' => (int)$picture['id'], 'targetFolderPath' => 'inbox'], $claims, 'copy-f7');
        $this->assertSame(200, $copy->getStatusCode(), (string)$copy->getContent());
        $node = $this->readNode((int)static::json($copy)['driveNode']['id'], $claims);
        $this->assertSame([9, 4, AIImageKind::EDITED], [$node['imageWidth'] ?? null, $node['imageHeight'] ?? null, $node['aiImageKind'] ?? null]);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed> the node of C7
     */
    protected function readNode(int $driveNodeId, array $claims): array
    {
        return static::json($this->callApi('GET', '/api/drive/nodes/' . $driveNodeId, null, $claims))['driveNode'];
    }
}

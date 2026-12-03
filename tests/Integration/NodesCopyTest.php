<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyResult;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * G6 `POST /spaces/{id}/nodes/copy`: files and folders into a folder of the same or another space. Folders with their
 * subtree (empty folders too), only released files, one item per node asked for, `skippedInside`, the copy names, a
 * shared blob in the same space, a store copy with quota in another, the refusals and the limits.
 */
class NodesCopyTest extends ServerApiTestCase
{
    protected int $sourceSpaceId;

    protected int $targetSpaceId;

    /** @var array<string, mixed> */
    protected array $claims;

    /** @var array<string, int> label => node id */
    protected array $nodeIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceSpaceId = (int)$this->createSpace('copy-source', ['copy-source'])['id'];
        $this->targetSpaceId = (int)$this->createSpace('copy-target', ['copy-target'])['id'];
        $this->claims = static::writerClaims('account:1', ['copy-source', 'copy-target']);
        $this->nodeIds['Berichte'] = $this->createFolder('Berichte', null);
        $this->nodeIds['Berichte/2026'] = $this->createFolder('2026', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/leer'] = $this->createFolder('leer', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/plan.txt'] = $this->upload('plan.txt', 'plan in Berichte', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/2026/q1.txt'] = $this->upload('q1.txt', 'erstes Quartal', $this->nodeIds['Berichte/2026']);
        $this->nodeIds['Berichte/2026/blocked.txt'] = $this->upload('blocked.txt', 'blockiert', $this->nodeIds['Berichte/2026']);
        $this->nodeIds['plan.txt'] = $this->upload('plan.txt', 'plan at the root', null);
        $this->nodeIds['pending.txt'] = $this->upload('pending.txt', 'still scanned', null);
        $this->setBlobState($this->nodeIds['Berichte/2026/blocked.txt'], 'BLOCKED', 'SCAN_INFECTED');
        $this->setBlobState($this->nodeIds['pending.txt'], 'PENDING', null);
    }

    public function testInTheSameSpaceFoldersAndFilesAreCopiedWithCopyNamesAndTheBlobIsShared(): void
    {
        $result = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte'], $this->nodeIds['plan.txt'], $this->nodeIds['pending.txt'], 999999], null, null, 'copy-1');
        $items = array_column(static::elements($result['items']), null, 'sourceDriveNodeId');
        $this->assertCount(4, $items, 'one item per node asked for');
        $this->assertTrue($items[$this->nodeIds['Berichte']]['isCopied']);
        $this->assertSame('Berichte (copy)', $items[$this->nodeIds['Berichte']]['name'], 'a taken folder name gets the copy name, no extension split');
        $this->assertSame('plan (copy).txt', $items[$this->nodeIds['plan.txt']]['name']);
        $this->assertFalse($items[$this->nodeIds['plan.txt']]['isPending'], 'the same space shares the released blob: nothing to scan');
        $this->assertSame(DriveNodeCopyResult::REASON_NOT_RELEASED, $items[$this->nodeIds['pending.txt']]['reasonCode']);
        $this->assertSame(DriveNodeCopyResult::REASON_NOT_FOUND, $items[999999]['reasonCode']);
        $this->assertSame(2, $result['processedCount']);
        $this->assertSame(3, $result['fileCount'], 'plan.txt, Berichte/plan.txt, Berichte/2026/q1.txt');
        $this->assertSame(3, $result['folderCount'], 'Berichte, 2026, the empty leer');
        $this->assertEqualsCanonicalizing([$this->nodeIds['pending.txt'], 999999], array_column(static::elements($result['skipped']), 'driveNodeId'));
        $inside = static::elements($result['skippedInside']);
        $this->assertCount(1, $inside);
        $this->assertSame(DriveNodeCopyResult::REASON_BLOCKED, $inside[0]['reasonCode']);
        $this->assertSame('Berichte/2026/blocked.txt', ltrim($inside[0]['path'], '/'));

        $copiedFolderId = (int)$items[$this->nodeIds['Berichte']]['driveNodeId'];
        $this->assertSame(['2026', 'leer', 'plan.txt'], $this->childNames($this->sourceSpaceId, $copiedFolderId));
        $copied2026 = $this->childIdByName($this->sourceSpaceId, $copiedFolderId, '2026');
        $this->assertSame(['q1.txt'], $this->childNames($this->sourceSpaceId, $copied2026), 'the blocked file is left out');
        $copiedPlanId = (int)$items[$this->nodeIds['plan.txt']]['driveNodeId'];
        $this->assertSame($this->findBlobId($this->nodeIds['plan.txt']), $this->findBlobId($copiedPlanId), 'one blob for both');
        $copiedNode = static::json($this->callApi('GET', '/api/drive/nodes/' . $copiedPlanId, null, $this->claims))['driveNode'];
        $this->assertSame($this->nodeIds['plan.txt'], (int)$copiedNode['copiedFromNodeId']);

        // the copy name taken too: numbered; a host's template in its language
        $again = $this->copy($this->sourceSpaceId, [$this->nodeIds['plan.txt']], null, null, 'copy-2');
        $this->assertSame('plan (copy 2).txt', static::elements($again['items'])[0]['name']);
        $german = $this->copy($this->sourceSpaceId, [$this->nodeIds['plan.txt']], null, null, 'copy-3', ['copyNameTemplate' => '%name% (Kopie)', 'copyNameTemplateNumbered' => '%name% (Kopie %number%)']);
        $this->assertSame('plan (Kopie).txt', static::elements($german['items'])[0]['name']);
        // a free name stays as it is
        $intoFolder = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte/2026/q1.txt']], null, $this->nodeIds['Berichte/leer'], 'copy-4');
        $this->assertSame('q1.txt', static::elements($intoFolder['items'])[0]['name']);
    }

    public function testIntoAnotherSpaceTheContentIsCopiedInTheStoreWithinTheQuota(): void
    {
        $result = $this->copy($this->sourceSpaceId, [$this->nodeIds['plan.txt'], $this->nodeIds['Berichte']], $this->targetSpaceId, null, 'cross-1');
        $items = array_column(static::elements($result['items']), null, 'sourceDriveNodeId');
        $copiedPlanId = (int)$items[$this->nodeIds['plan.txt']]['driveNodeId'];
        $this->assertSame('plan.txt', $items[$this->nodeIds['plan.txt']]['name'], 'free in the target: its own name');
        $this->assertNotSame($this->findBlobId($this->nodeIds['plan.txt']), $this->findBlobId($copiedPlanId), 'a blob of the target space');
        $this->assertSame('RELEASED', $this->findBlobState($copiedPlanId), 'ingested (scanned) in the target; synchronous in the tests');
        $this->assertSame($this->targetSpaceId, $this->findBlobSpaceId($copiedPlanId), 'the blob of the copy belongs to the target space');
        $this->assertFalse($items[$this->nodeIds['plan.txt']]['isPending']);
        $this->assertSame(['Berichte', 'plan.txt'], $this->childNames($this->targetSpaceId, null));

        // the target's quota: what does not fit is left out with its reason, the rest is copied
        $limits = $this->callApi('POST', '/api/drive/system/spaces/' . $this->targetSpaceId . '/limits', ['quotaBytes' => $this->findUsedBytes($this->targetSpaceId) + 5], static::systemClaims(), 'quota-1');
        $this->assertSame(200, $limits->getStatusCode(), (string)$limits->getContent());
        // new content (a released blob of the same SHA-256 in the target would be reused without bytes)
        $bigNodeId = $this->upload('big.txt', str_repeat('more than five bytes ', 4), null);
        $full = $this->copy($this->sourceSpaceId, [$bigNodeId], $this->targetSpaceId, null, 'cross-2');
        $this->assertSame(DriveNodeCopyResult::REASON_QUOTA_EXCEEDED, static::elements($full['items'])[0]['reasonCode']);
    }

    public function testAnInfectedOrBlockedFileNeverReleasedIsBlockedNotPending(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // as a real infected first upload: no released version, only the newest one, its blob BLOCKED
        $connection->executeStatement('UPDATE "DriveNodes" SET "currentVersionId" = NULL WHERE "id" = ?', [$this->nodeIds['Berichte/2026/blocked.txt']]);
        $typeRefusedId = $this->upload('programm.txt', 'MZ not a text', null);
        $this->setBlobState($typeRefusedId, 'BLOCKED', 'TYPE_POLICY');
        $connection->executeStatement('UPDATE "DriveNodes" SET "currentVersionId" = NULL WHERE "id" = ?', [$typeRefusedId]);

        $single = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte/2026/blocked.txt'], $typeRefusedId, $this->nodeIds['pending.txt']], null, null, 'blocked-1');
        $items = array_column(static::elements($single['items']), null, 'sourceDriveNodeId');
        $this->assertSame(DriveNodeCopyResult::REASON_BLOCKED, $items[$this->nodeIds['Berichte/2026/blocked.txt']]['reasonCode'], 'infected: BLOCKED, never NOT_RELEASED');
        $this->assertSame(DriveNodeCopyResult::REASON_BLOCKED, $items[$typeRefusedId]['reasonCode'], 'refused by the type rules: BLOCKED');
        $this->assertSame(DriveNodeCopyResult::REASON_NOT_RELEASED, $items[$this->nodeIds['pending.txt']]['reasonCode'], 'a scan still running: NOT_RELEASED');

        $folder = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte/2026']], null, null, 'blocked-2');
        $inside = static::elements($folder['skippedInside']);
        $this->assertSame([DriveNodeCopyResult::REASON_BLOCKED], array_column($inside, 'reasonCode'), 'inside a copied folder too');
    }

    public function testRefusals(): void
    {
        $intoItself = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte']], null, $this->nodeIds['Berichte/2026'], 'refuse-1');
        $this->assertSame(DriveNodeCopyResult::REASON_INTO_ITSELF, static::elements($intoItself['items'])[0]['reasonCode']);
        $intoSelf = $this->copy($this->sourceSpaceId, [$this->nodeIds['Berichte']], null, $this->nodeIds['Berichte'], 'refuse-2');
        $this->assertSame(DriveNodeCopyResult::REASON_INTO_ITSELF, static::elements($intoSelf['items'])[0]['reasonCode']);

        $tooMany = $this->callApi('POST', '/api/drive/spaces/' . $this->sourceSpaceId . '/nodes/copy', ['driveNodeIds' => range(1, DriveNodeCopyResult::MAX_COPY_NODES + 1)], $this->claims, 'refuse-3');
        $this->assertSame(400, $tooMany->getStatusCode());
        $badTemplate = $this->callApi('POST', '/api/drive/spaces/' . $this->sourceSpaceId . '/nodes/copy', ['driveNodeIds' => [$this->nodeIds['plan.txt']], 'copyNameTemplate' => 'Kopie'], $this->claims, 'refuse-4');
        $this->assertSame(400, $badTemplate->getStatusCode());
        $noFolder = $this->callApi('POST', '/api/drive/spaces/' . $this->sourceSpaceId . '/nodes/copy', ['driveNodeIds' => [$this->nodeIds['plan.txt']], 'targetFolderNodeId' => 999999], $this->claims, 'refuse-5');
        $this->assertSame(404, $noFolder->getStatusCode());

        // read right on the source only: the target is not writable
        $readerClaims = static::userClaims('account:2', [['scopeKeys' => ['copy-source'], 'rights' => ['READ']], ['scopeKeys' => ['copy-target'], 'rights' => ['READ']]]);
        $noWrite = $this->callApi('POST', '/api/drive/spaces/' . $this->sourceSpaceId . '/nodes/copy', ['driveNodeIds' => [$this->nodeIds['plan.txt']], 'targetDriveSpaceId' => $this->targetSpaceId], $readerClaims, 'refuse-6');
        $this->assertContains($noWrite->getStatusCode(), [403, 404], (string)$noWrite->getContent());
        $this->assertSame([], $this->childNames($this->targetSpaceId, null), 'nothing written');
    }

    /**
     * @param int[] $driveNodeIds
     * @param array<string, mixed> $extraBody
     * @return array<string, mixed> the result
     */
    protected function copy(int $sourceSpaceId, array $driveNodeIds, ?int $targetSpaceId, ?int $targetFolderNodeId, string $operationKey, array $extraBody = []): array
    {
        $body = ['driveNodeIds' => $driveNodeIds] + ($targetSpaceId !== null ? ['targetDriveSpaceId' => $targetSpaceId] : [])
            + ($targetFolderNodeId !== null ? ['targetFolderNodeId' => $targetFolderNodeId] : []) + $extraBody;
        $response = $this->callApi('POST', '/api/drive/spaces/' . $sourceSpaceId . '/nodes/copy', $body, $this->claims, $operationKey);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return static::json($response)['result'];
    }

    /** @return string[] the live children's names, sorted */
    protected function childNames(int $driveSpaceId, ?int $folderNodeId): array
    {
        $query = $folderNodeId !== null ? '?folderNodeId=' . $folderNodeId : '';
        $response = $this->callApi('GET', '/api/drive/spaces/' . $driveSpaceId . '/children' . $query, null, $this->claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $names = array_column(static::elements(static::json($response)['items']), 'name');
        sort($names);
        return $names;
    }

    protected function childIdByName(int $driveSpaceId, int $folderNodeId, string $name): int
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $driveSpaceId . '/children?folderNodeId=' . $folderNodeId, null, $this->claims);
        foreach (static::elements(static::json($response)['items']) as $item) {
            if ($item['name'] === $name) {
                return (int)$item['id'];
            }
        }
        $this->fail('no child ' . $name);
    }

    protected function findBlobId(int $nodeId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT "currentVersionId" FROM "DriveNodes" WHERE "id" = ?)',
            [$nodeId]
        );
    }

    protected function findBlobState(int $nodeId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ?', [$this->findBlobId($nodeId)]);
    }

    protected function findBlobSpaceId(int $nodeId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveSpaceId" FROM "DriveBlobs" WHERE "id" = ?', [$this->findBlobId($nodeId)]);
    }

    protected function findUsedBytes(int $driveSpaceId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "usedBytes" FROM "DriveSpaces" WHERE "id" = ?', [$driveSpaceId]);
    }

    protected function createFolder(string $name, ?int $parentNodeId): int
    {
        $body = ['name' => $name] + ($parentNodeId !== null ? ['parentNodeId' => $parentNodeId] : []);
        $folder = $this->callApi('POST', '/api/drive/spaces/' . $this->sourceSpaceId . '/folders', $body, $this->claims, 'folder-' . md5($name . $parentNodeId));
        $this->assertSame(200, $folder->getStatusCode(), (string)$folder->getContent());
        return (int)static::json($folder)['driveNode']['id'];
    }

    protected function upload(string $name, string $content, ?int $folderNodeId): int
    {
        $uploaded = $this->uploadFile($this->sourceSpaceId, $name, $content, $this->claims, $folderNodeId !== null ? ['folderNodeId' => $folderNodeId] : [], 'copy-' . md5($name . $folderNodeId));
        return (int)$uploaded['driveNode']['id'];
    }

    protected function setBlobState(int $nodeId, string $state, ?string $reasonCode): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveBlobs" SET "state" = ?, "stateReasonCode" = ? WHERE "id" = (SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT COALESCE("currentVersionId", "latestVersionId") FROM "DriveNodes" WHERE "id" = ?))',
            [$state, $reasonCode, $nodeId]
        );
    }
}

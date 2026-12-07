<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyResult;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * docs/api.md 4.14: a new or changed name with a control, text-direction or invisible character answers 400
 * NAME_UNSAFE_CHARACTERS on every path (C8, C9, C10, C17, F5 and its folder path, F7, G6); a stored name that holds
 * one still lists, downloads, moves, takes a new version, restores, goes into a ZIP (as `_`) and can be renamed clean.
 */
class NodeNameCharactersTest extends ServerApiTestCase
{
    /** @var string Shows as `Invoiceexe.pdf` */
    public const string SPOOFED_NAME = "Invoice\u{202E}fdp.exe";

    protected int $driveSpaceId;

    protected int $rootNodeId;

    /** @var array<string, mixed> */
    protected array $claims;

    protected function setUp(): void
    {
        parent::setUp();
        $space = $this->createSpace('names', ['names']);
        $this->driveSpaceId = (int)$space['id'];
        $this->rootNodeId = (int)$space['rootNodeId'];
        $this->claims = static::writerClaims('account:1', ['names']);
    }

    public function testEveryPathRefusesANewUnsafeName(): void
    {
        $folder = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => "Ordner\u{200B}"], $this->claims, 'c8');
        $this->assertRefused($folder, 'C8');
        $folderPath = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folderPaths', ['path' => "a/b\u{2066}c"], $this->claims, 'c9');
        $this->assertRefused($folderPath, 'C9');
        $freeName = $this->callApi('GET', '/api/drive/nodes/' . $this->rootNodeId . '/freeName?name=' . rawurlencode(self::SPOOFED_NAME), null, $this->claims);
        $this->assertRefused($freeName, 'C17');

        $fileId = (int)$this->uploadFile($this->driveSpaceId, 'plain.txt', 'plain', $this->claims, [], 'plain')['driveNode']['id'];
        $rename = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => self::SPOOFED_NAME], $this->claims, 'c10');
        $this->assertRefused($rename, 'C10');
        // (C0 and C1 controls do not reach the service through JSON: the request layer drops them; the unit test covers them)
        $wordJoiner = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => "plain\u{2060}.txt"], $this->claims, 'c10-joiner');
        $this->assertRefused($wordJoiner, 'C10 with a word joiner');
        $tagCharacters = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => "plain\u{E0069}\u{E0067}.txt"], $this->claims, 'c10-tag');
        $this->assertRefused($tagCharacters, 'C10 with tag characters');
        $lineSeparator = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => "plain\u{2028}.txt"], $this->claims, 'c10-line-separator');
        $this->assertRefused($lineSeparator, 'C10 with a line separator');
        $joinersOnly = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => "\u{200D}\u{200C}"], $this->claims, 'c10-joiners-only');
        $this->assertRefused($joinersOnly, 'C10 with joiners only');
        $this->assertSame('plain.txt', $this->findStoredName($fileId));

        $upload = $this->completeUpload(self::SPOOFED_NAME, 'spoofed', [], 'f5');
        $this->assertRefused($upload, 'F5');
        $uploadIntoPath = $this->completeUpload('clean.txt', 'into a spoofed folder', ['folderPath' => "in\u{FEFF}box"], 'f5-path');
        $this->assertRefused($uploadIntoPath, 'F5 folder path');
        $import = $this->completeUpload("import\u{061C}.txt", 'imported', ['fileWrite' => ['origin' => DriveNode::ORIGIN_IMPORT, 'importSourceName' => 'media', 'importProvider' => 'library']], 'f5-import');
        $this->assertRefused($import, 'F5 import');

        $copy = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/copies', ['sourceDriveNodeId' => $fileId, 'name' => "copy\u{200F}.txt"], $this->claims, 'f7');
        $this->assertRefused($copy, 'F7');

        $this->assertSame(['plain.txt'], $this->findLiveNames(), 'nothing of the refused calls was written');

        // the joiners U+200C / U+200D inside a name are allowed (Persian, emoji sequences)
        $persianName = "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}.txt";
        $joinerRename = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => $persianName], $this->claims, 'c10-zwnj');
        $this->assertLessThan(300, $joinerRename->getStatusCode(), (string)$joinerRename->getContent());
        $this->assertSame($persianName, $this->findStoredName($fileId));
    }

    public function testAStoredUnsafeNameKeepsWorkingAndCanBeRenamedClean(): void
    {
        $folderId = (int)static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => 'Ablage'], $this->claims, 'folder'))['driveNode']['id'];
        $fileId = (int)$this->uploadFile($this->driveSpaceId, 'legacy.txt', 'legacy content', $this->claims, [], 'legacy')['driveNode']['id'];
        $legacyFolderId = (int)static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => 'legacy-folder'], $this->claims, 'legacy-folder'))['driveNode']['id'];
        $this->writeStoredName($fileId, self::SPOOFED_NAME);
        $this->writeStoredName($legacyFolderId, "Alt\u{200B}ordner");

        // lists and downloads
        $this->assertContains(self::SPOOFED_NAME, $this->findLiveNames());
        $bytes = $this->callApi('GET', '/api/drive/nodes/' . $fileId . '/bytes', null, $this->claims);
        $this->assertSame('legacy content', static::body($bytes));

        // a new version onto the live file of that name (F5)
        $newVersion = $this->completeUpload(self::SPOOFED_NAME, 'second version', ['replaceExisting' => true], 'version');
        $this->assertSame(200, $newVersion->getStatusCode(), (string)$newVersion->getContent());
        $this->assertSame($fileId, (int)static::json($newVersion)['driveNode']['id'], 'a version of the same node');

        // moves without a new name (C10, G1)
        $moved = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['targetFolderNodeId' => $folderId], $this->claims, 'move');
        $this->assertSame(200, $moved->getStatusCode(), (string)$moved->getContent());
        $bulkMoved = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/nodes/move', ['driveNodeIds' => [$legacyFolderId], 'targetFolderNodeId' => $folderId], $this->claims, 'bulk-move'));
        $this->assertSame(1, $bulkMoved['result']['processedCount'], (string)json_encode($bulkMoved));

        // into a ZIP: the characters become `_`
        $prepared = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$folderId]], $this->claims);
        $this->assertSame(200, $prepared->getStatusCode(), (string)$prepared->getContent());
        $entries = $this->downloadZipEntries((int)static::json($prepared)['driveArchiveId']);
        $this->assertArrayHasKey('Ablage/Invoice_fdp.exe', $entries);
        $this->assertSame('second version', $entries['Ablage/Invoice_fdp.exe']);
        $this->assertArrayHasKey('Ablage/Alt_ordner/', $entries);

        // a copy is a new name: left out with the code, before anything is copied
        $copy = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/nodes/copy', ['driveNodeIds' => [$fileId, $legacyFolderId]], $this->claims, 'g6'))['result'];
        $items = array_column(static::elements($copy['items']), null, 'sourceDriveNodeId');
        $this->assertSame(DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS, $items[$fileId]['reasonCode']);
        $this->assertSame(DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS, $items[$legacyFolderId]['reasonCode']);
        $this->assertSame([DriveReasonCodes::NAME_UNSAFE_CHARACTERS, DriveReasonCodes::NAME_UNSAFE_CHARACTERS], array_column(static::elements($copy['skipped']), 'reasonCode'));

        // trash and restore keep it
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/trash', null, $this->claims, 'trash')->getStatusCode());
        $restored = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/restore', null, $this->claims, 'restore');
        $this->assertSame(200, $restored->getStatusCode(), (string)$restored->getContent());
        $this->assertSame(self::SPOOFED_NAME, $this->findStoredName($fileId));

        // a changed name meets the rule; a clean one passes
        $this->assertRefused($this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => "Invoice\u{202E}fdp2.exe"], $this->claims, 'rename-unsafe'), 'C10 rename to another unsafe name');
        $cleaned = $this->callApi('POST', '/api/drive/nodes/' . $fileId . '/move', ['name' => 'Invoice.exe'], $this->claims, 'rename-clean');
        $this->assertSame(200, $cleaned->getStatusCode(), (string)$cleaned->getContent());
        $this->assertSame('Invoice.exe', $this->findStoredName($fileId));
    }

    protected function assertRefused(Response $response, string $path): void
    {
        $this->assertSame(400, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $body = static::json($response);
        $this->assertSame(DriveReasonCodes::NAME_UNSAFE_CHARACTERS, $body['reasonCode'] ?? null, $path . ': ' . $response->getContent());
        $this->assertStringContainsString('<U+', (string)$response->getContent(), $path . ': the character is named visibly');
        $this->assertSame(0, preg_match(ServerDriveNode::ESCAPED_NAME_CHARACTERS_PATTERN, (string)json_decode((string)$response->getContent())->error), $path . ': no raw character in the message');
    }

    /**
     * F2, F3, F5 for a name; the answer of F5
     *
     * @param array<string, mixed> $completeFields
     */
    protected function completeUpload(string $name, string $content, array $completeFields, string $keyPrefix): Response
    {
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/uploads', [
            'sizeBytes' => strlen($content),
            'contentType' => 'text/plain',
        ], $this->claims, $keyPrefix . '-reserve'))['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $put = $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
            $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        }
        return $this->callApi('POST', '/api/drive/uploads/' . (int)$reservation['driveBlobId'] . '/complete', ['name' => $name] + $completeFields, $this->claims, $keyPrefix . '-complete');
    }

    /** As a name stored before the rule: written past the service */
    protected function writeStoredName(int $driveNodeId, string $name): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveNodes" SET "name" = ?, "nameSlot" = ?, "nameFolded" = ? WHERE "id" = ?',
            [$name, $name, DriveNode::foldName($name), $driveNodeId]
        );
    }

    protected function findStoredName(int $driveNodeId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "name" FROM "DriveNodes" WHERE "id" = ?', [$driveNodeId]);
    }

    /** @return string[] the live root children's names, as C1 lists them */
    protected function findLiveNames(): array
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children', null, $this->claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return array_column(static::elements(static::json($response)['items']), 'name');
    }

    /** @return array<string, string> E6 then E7: the ZIP's entries, name => content (folders '') */
    protected function downloadZipEntries(int $driveArchiveId): array
    {
        $delivery = $this->callApi('POST', '/api/drive/archives/' . $driveArchiveId . '/deliveries', null, $this->claims);
        $this->assertSame(200, $delivery->getStatusCode(), (string)$delivery->getContent());
        $stream = $this->callBytes('GET', (string)static::json($delivery)['url']);
        $this->assertSame(200, $stream->getStatusCode());
        $zipPath = (string)tempnam(sys_get_temp_dir(), 'names-test');
        file_put_contents($zipPath, static::body($stream));
        $zipArchive = new ZipArchive();
        $this->assertTrue($zipArchive->open($zipPath) === true);
        $entries = [];
        for ($index = 0; $index < $zipArchive->numFiles; $index++) {
            $entryName = (string)$zipArchive->getNameIndex($index);
            $entries[$entryName] = str_ends_with($entryName, '/') ? '' : (string)$zipArchive->getFromIndex($index);
        }
        $zipArchive->close();
        unlink($zipPath);
        return $entries;
    }
}

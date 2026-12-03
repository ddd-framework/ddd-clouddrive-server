<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * C1 and C3 orders (natural names, updated, kind, extension, status, uploader), the families with CODE and OTHER, the
 * change window, the uploader filter, C18 and the stable pages of every order (limit 2, every page put together).
 */
class ListSortAndFilterTest extends ServerApiTestCase
{
    /** @var array<string, string> name => content type the test gives the file */
    public const array FILES = [
        'Datei 10.txt' => 'text/plain',
        'Datei 2.txt' => 'text/plain',
        'datei 3.md' => 'text/markdown',
        'Äpfel.pdf' => 'application/pdf',
        'app.py' => 'text/plain',
        'config.json' => 'application/json',
        'notes.log' => 'text/plain',
        'photo.png' => 'application/octet-stream',
        'archive.zip' => 'application/zip',
        'README' => 'text/plain',
        'blob.xyz' => 'application/x-unknown',
    ];

    /** @var string[] What account:2 uploads; account:1 the rest and the folders */
    public const array FILES_OF_SECOND_UPLOADER = ['app.py', 'photo.png', 'README'];

    protected int $driveSpaceId;

    /** @var array<string, int> name => node id */
    protected array $nodeIds = [];

    /** @var array<string, mixed> */
    protected array $firstClaims;

    protected function setUp(): void
    {
        parent::setUp();
        $space = $this->createSpace('library', ['library']);
        $this->driveSpaceId = (int)$space['id'];
        $this->firstClaims = static::writerClaims('account:1', ['library']);
        $secondClaims = static::writerClaims('account:2', ['library']);
        foreach (['Ordner 10', 'ordner 2'] as $folderName) {
            $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => $folderName], $this->firstClaims, 'folder-' . md5($folderName)));
            $this->nodeIds[$folderName] = (int)$folder['driveNode']['id'];
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach (self::FILES as $name => $contentType) {
            $claims = in_array($name, self::FILES_OF_SECOND_UPLOADER, true) ? $secondClaims : $this->firstClaims;
            // operation keys take no spaces or umlauts: uploaded under a plain name, then renamed
            $uploaded = $this->uploadFile($this->driveSpaceId, 'upload-' . md5($name) . '.dat', str_repeat($name, 1 + count($this->nodeIds)), $claims, [], 'list');
            $this->nodeIds[$name] = (int)$uploaded['driveNode']['id'];
            $renamed = $this->callApi('POST', '/api/drive/nodes/' . $this->nodeIds[$name] . '/move', ['name' => $name], $claims, 'rename-' . md5($name));
            $this->assertSame(200, $renamed->getStatusCode(), (string)$renamed->getContent());
            // the type the ingest stored is replaced by the one the case needs
            $connection->executeStatement('UPDATE "DriveNodes" SET "contentType" = ? WHERE "id" = ?', [$contentType, $this->nodeIds[$name]]);
        }
        $nested = $this->uploadFile($this->driveSpaceId, 'inner.txt', 'inside', $secondClaims, ['folderNodeId' => $this->nodeIds['ordner 2']], 'list-inner');
        $this->nodeIds['inner.txt'] = (int)$nested['driveNode']['id'];
        // one change date per node, in the order of FILES (the folders older), the README the oldest
        $day = 1;
        foreach ($this->nodeIds as $name => $nodeId) {
            $connection->executeStatement('UPDATE "DriveNodes" SET "updated" = ? WHERE "id" = ?', [sprintf('2026-03-%02d 12:00:00', $day++), $nodeId]);
        }
        $connection->executeStatement('UPDATE "DriveNodes" SET "updated" = \'2026-01-15 12:00:00\' WHERE "id" = ?', [$this->nodeIds['README']]);
    }

    public function testNaturalNameOrderCaseAndAccentsDoNotMatter(): void
    {
        $expected = ['ordner 2', 'Ordner 10', 'Äpfel.pdf', 'app.py', 'archive.zip', 'blob.xyz', 'config.json', 'Datei 2.txt', 'datei 3.md', 'Datei 10.txt', 'notes.log', 'photo.png', 'README'];
        $this->assertSame($expected, $this->listAllNames(''), 'plain listing, keyset cursor');
        $this->assertSame($expected, $this->listAllNames('orderBy=name&orderDirection=asc&recursive=0&query='), 'the same order');
        $descending = ['Ordner 10', 'ordner 2', ...array_reverse(array_slice($expected, 2))];
        $this->assertSame($descending, $this->listAllNames('orderBy=name&orderDirection=desc'), 'folders stay first');
        $page = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?limit=2', null, $this->firstClaims));
        $this->assertStringStartsWith('n:FOLDER' . "\t" . 'Ordner 10' . "\t", (string)$page['nextCursor'], 'the keyset cursor names the id');
    }

    public function testEveryOrderPagesStablyInBothDirections(): void
    {
        foreach (['name', 'created', 'updated', 'size', 'kind', 'extension', 'status', 'uploader'] as $orderBy) {
            foreach (['asc', 'desc'] as $orderDirection) {
                $query = 'orderBy=' . $orderBy . '&orderDirection=' . $orderDirection;
                $onePage = $this->listNames($query, 100);
                $this->assertCount(13, $onePage, $query);
                $this->assertSame($onePage, $this->listAllNames($query, 2), $query . ': the pages of 2 put together are the list of one page');
                $recursiveOnePage = $this->listNames($query . '&recursive=1', 100);
                $this->assertCount(14, $recursiveOnePage, $query);
                $this->assertSame($recursiveOnePage, $this->listAllNames($query . '&recursive=1', 2), $query . ': recursive, pages of 2');
            }
        }
    }

    public function testUpdatedKindExtensionStatusAndUploaderOrders(): void
    {
        $this->assertSame(
            ['Ordner 10', 'ordner 2', 'README', 'Datei 10.txt', 'Datei 2.txt', 'datei 3.md', 'Äpfel.pdf', 'app.py', 'config.json', 'notes.log', 'photo.png', 'archive.zip', 'blob.xyz'],
            $this->listNames('orderBy=updated')
        );
        $this->assertSame(
            ['ordner 2', 'Ordner 10', 'Äpfel.pdf', 'config.json', 'app.py', 'README', 'notes.log', 'datei 3.md', 'Datei 2.txt', 'Datei 10.txt', 'photo.png', 'archive.zip', 'blob.xyz'],
            $this->listNames('orderBy=kind'),
            'PDF, CODE, TEXT, IMAGE, ARCHIVE, OTHER; inside a family by extension, then by name'
        );
        $this->assertSame(
            ['ordner 2', 'Ordner 10', 'README', 'config.json', 'notes.log', 'datei 3.md', 'Äpfel.pdf', 'photo.png', 'app.py', 'Datei 2.txt', 'Datei 10.txt', 'blob.xyz', 'archive.zip'],
            $this->listNames('orderBy=extension')
        );
        $this->assertSame(
            ['ordner 2', 'Ordner 10', 'archive.zip', 'blob.xyz', 'Datei 2.txt', 'Datei 10.txt', 'app.py', 'photo.png', 'Äpfel.pdf', 'datei 3.md', 'notes.log', 'config.json', 'README'],
            $this->listNames('orderBy=extension&orderDirection=desc'),
            'the extension descending, the name ascending within one'
        );

        $this->setBlobState($this->nodeIds['app.py'], 'BLOCKED', 'SCAN_INFECTED');
        $this->setBlobState($this->nodeIds['config.json'], 'BLOCKED', 'TYPE_POLICY');
        $this->setBlobState($this->nodeIds['notes.log'], 'PENDING', null);
        $statusPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?orderBy=status&limit=100', null, $this->firstClaims));
        $names = array_column(static::elements($statusPage['driveNodes']), 'name');
        $this->assertSame(['ordner 2', 'Ordner 10'], array_slice($names, 0, 2));
        $this->assertSame(['notes.log', 'config.json', 'app.py'], array_slice($names, -3), 'pending, blocked, infected after the clean ones');
        $this->assertSame(['PENDING', 'BLOCKED', 'INFECTED'], array_slice(array_column(static::elements($statusPage['items']), 'scanStatus'), -3));
        $this->assertSame('app.py', $this->listNames('orderBy=status&orderDirection=desc')[2], 'descending: infected first after the folders');

        $byKey = $this->listNames('orderBy=uploader');
        $this->assertSame(['app.py', 'photo.png', 'README'], array_slice($byKey, -3), 'without the host\'s order: by principal key, account:2 after account:1');
        $byHostOrder = $this->listNames('orderBy=uploader&uploaderOrder=' . rawurlencode('account:2,account:1'));
        $this->assertSame(['ordner 2', 'Ordner 10', 'app.py', 'photo.png', 'README'], array_slice($byHostOrder, 0, 5), 'the host\'s order of names first, the name within one');
    }

    public function testFamiliesFilterMatchesTheFamilyOfEachItem(): void
    {
        $allItems = static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?recursive=1&orderBy=name&limit=100', null, $this->firstClaims))['items']);
        $familyOfName = [];
        foreach ($allItems as $item) {
            if (($item['nodeType'] ?? '') === 'FILE') {
                $familyOfName[$item['name']] = $item['family'];
            }
        }
        $this->assertSame('CODE', $familyOfName['app.py'], 'text/plain with a code extension');
        $this->assertSame('CODE', $familyOfName['config.json']);
        $this->assertSame('TEXT', $familyOfName['README'], 'text/plain without an extension');
        $this->assertSame('IMAGE', $familyOfName['photo.png'], 'an unspecific type: the extension decides');
        $this->assertSame('OTHER', $familyOfName['blob.xyz']);
        foreach (DriveFileFamily::FAMILIES as $family) {
            $filtered = $this->listNames('recursive=1&families=' . $family);
            $expected = array_keys(array_filter($familyOfName, static fn(string $itemFamily): bool => $itemFamily === $family));
            sort($filtered);
            sort($expected);
            $this->assertSame($expected, $filtered, "families={$family}: the SQL filter and findFamily() agree");
        }
        $this->assertSame(['Äpfel.pdf', 'app.py', 'config.json'], $this->listNames('families=PDF,code'));
        $this->assertSame(['Äpfel.pdf', 'blob.xyz', 'photo.png'], $this->listNames('family=PDF&families=IMAGE,OTHER'), 'family adds to families');
        $this->assertSame(400, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?families=PDF,FOO', null, $this->firstClaims)->getStatusCode());
        $this->assertSame(400, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?orderBy=colour', null, $this->firstClaims)->getStatusCode());
        $search = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/search?query=a&families=CODE&orderBy=name', null, $this->firstClaims));
        $this->assertSame(['app.py'], array_column(static::elements($search['driveNodes']), 'name'), 'C3 takes the families too');
    }

    public function testAudioIsAFamilyOfItsOwnSortedAfterVideo(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach (['song.mp3' => 'application/octet-stream', 'voice.m4a' => 'audio/mp4', 'take.ogg' => 'application/ogg', 'clip.mp4' => 'video/mp4', 'memo.wav' => 'text/plain'] as $name => $contentType) {
            $uploaded = $this->uploadFile($this->driveSpaceId, $name, 'audio ' . $name, $this->firstClaims, [], 'audio');
            $connection->executeStatement('UPDATE "DriveNodes" SET "contentType" = ? WHERE "id" = ?', [$contentType, (int)$uploaded['driveNode']['id']]);
        }
        $this->assertSame(['memo.wav', 'song.mp3', 'take.ogg', 'voice.m4a'], $this->listNames('families=AUDIO&orderBy=name'), 'by type, by extension, a weak type with an audio extension');
        $items = static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?families=audio,VIDEO&orderBy=kind&limit=100', null, $this->firstClaims))['items']);
        $this->assertSame(['clip.mp4', 'voice.m4a', 'song.mp3', 'take.ogg', 'memo.wav'], array_column($items, 'name'), 'VIDEO before AUDIO, inside AUDIO by extension');
        $this->assertSame(['VIDEO', 'AUDIO', 'AUDIO', 'AUDIO', 'AUDIO'], array_column($items, 'family'));
        $this->assertSame('AUDIO', DriveFileFamily::findFamily('audio/flac', 'x.flac'));
        $this->assertSame('VIDEO', DriveFileFamily::findFamily('video/ogg', 'x.ogv'));
        $kindOrder = $this->listNames('orderBy=kind');
        $this->assertLessThan(array_search('song.mp3', $kindOrder, true), array_search('clip.mp4', $kindOrder, true));
        $this->assertLessThan(array_search('archive.zip', $kindOrder, true), array_search('song.mp3', $kindOrder, true), 'AUDIO before ARCHIVE');
    }

    public function testUpdatedWindowUploaderFilterAndUploaders(): void
    {
        $this->assertSame(['README'], $this->listNames('updatedTo=2026-02-01'));
        $this->assertNotContains('README', $this->listNames('updatedFrom=2026-02-01'));
        $this->assertSame(['Ordner 10', 'ordner 2'], $this->listNames('updatedFrom=2026-03-01&updatedTo=2026-03-02&orderBy=updated'));
        $this->assertSame(400, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?updatedFrom=03.03.2026', null, $this->firstClaims)->getStatusCode());

        $this->assertSame(['app.py', 'photo.png', 'README'], $this->listNames('uploadedBy=' . rawurlencode('account:2')));
        $this->assertSame(['app.py', 'inner.txt', 'photo.png', 'README'], $this->listNames('recursive=1&uploadedBy=' . rawurlencode('account:2')));
        $this->assertSame([], $this->listNames('uploadedBy=' . rawurlencode('account:2') . '&createdByMe=1'), 'both creator filters must match');

        $uploaders = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/uploaders', null, $this->firstClaims));
        $this->assertFalse($uploaders['isTruncated']);
        $uploaderItems = static::elements($uploaders['items']);
        $this->assertSame(['account:1', 'account:2'], array_column($uploaderItems, 'principalKey'), 'most nodes first');
        $this->assertSame([10, 4], array_column($uploaderItems, 'nodeCount'));
        $this->assertSame([8, 4], array_column($uploaderItems, 'fileCount'));
        $this->assertSame('', implode('', array_filter(array_column($uploaderItems, 'name'))), 'names are the client\'s');
        $inFolder = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/uploaders?folderNodeId=' . $this->nodeIds['ordner 2'], null, $this->firstClaims));
        $this->assertSame(['account:2'], array_column(static::elements($inFolder['items']), 'principalKey'));
        $rootChildren = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/uploaders?folderNodeId=' . $this->rootNodeId(), null, $this->firstClaims));
        $this->assertSame([10, 3], array_column(static::elements($rootChildren['items']), 'nodeCount'), 'the root\'s children only');
        $rootRecursive = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/uploaders?recursive=1&folderNodeId=' . $this->rootNodeId(), null, $this->firstClaims));
        $this->assertSame([10, 4], array_column(static::elements($rootRecursive['items']), 'nodeCount'));
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/uploaders', null, static::userClaims('account:9'))->getStatusCode(), 'a space the caller cannot read');
    }

    public function testFamilyCountsAreTheListOfEachFamilyUnderTheOtherFilters(): void
    {
        foreach (['', 'recursive=1', 'recursive=1&query=a', 'uploadedBy=' . rawurlencode('account:2'), 'recursive=1&updatedFrom=2026-03-05'] as $filters) {
            $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?' . $filters . '&families=PDF&family=IMAGE&orderBy=size&limit=1', null, $this->firstClaims);
            $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
            $answer = static::json($response);
            $counts = array_column(static::elements($answer['items']), 'count', 'family');
            $this->assertSame(DriveFileFamily::FAMILIES, array_keys($counts), "{$filters}: every family in the families' order, the family filters ignored");
            foreach (DriveFileFamily::FAMILIES as $family) {
                $this->assertSame(count($this->listNames(ltrim($filters . '&families=' . $family, '&'))), $counts[$family], "{$filters}: {$family} counts what the list shows with that family alone");
            }
            $allNames = $this->listNames($filters);
            $this->assertSame(array_sum($counts), $answer['fileCount'], $filters);
            $this->assertSame(count($allNames), $answer['fileCount'] + $answer['folderCount'], "{$filters}: files and folders are the whole list");
        }
        $root = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts', null, $this->firstClaims));
        $rootCounts = array_column(static::elements($root['items']), 'count', 'family');
        $this->assertSame([], array_values(array_intersect(array_keys($root['items']), ['fileCount', 'folderCount'])), 'the totals stand only beside the set, never inside it');
        $rootCounts = array_filter($rootCounts);
        ksort($rootCounts);
        $this->assertSame(['ARCHIVE' => 1, 'CODE' => 2, 'IMAGE' => 1, 'OTHER' => 1, 'PDF' => 1, 'TEXT' => 5], $rootCounts, 'the root\'s children');
        $this->assertSame(2, $root['folderCount']);
        $inFolder = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?folderNodeId=' . $this->nodeIds['ordner 2'], null, $this->firstClaims));
        $this->assertSame(['TEXT' => 1], array_filter(array_column(static::elements($inFolder['items']), 'count', 'family')));
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts', null, static::userClaims('account:9'))->getStatusCode(), 'a space the caller cannot read');
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?folderNodeId=999999999', null, $this->firstClaims)->getStatusCode());
        $this->assertSame(400, $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?updatedFrom=gestern', null, $this->firstClaims)->getStatusCode());
    }

    public function testTextKindTakesCodeFilesToo(): void
    {
        $textHits = static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/search?query=a&kinds=TEXT&orderBy=name&limit=100', null, $this->firstClaims))['driveNodes']);
        $this->assertSame(['app.py', 'Datei 2.txt', 'datei 3.md', 'Datei 10.txt', 'README'], array_column($textHits, 'name'), 'TEXT and CODE: everything read as text');
        $pdfHits = static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/search?query=a&kinds=PDF&orderBy=name&limit=100', null, $this->firstClaims))['driveNodes']);
        $this->assertSame(['Äpfel.pdf'], array_column($pdfHits, 'name'));
        $this->assertSame(
            ['TEXT', 'CODE'],
            DriveNodesService::FAMILIES_BY_KIND['TEXT']
        );
    }

    public function testRecursiveWithAFolderIsTheFoldersSubtree(): void
    {
        $deepFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', ['name' => 'tief', 'parentNodeId' => $this->nodeIds['ordner 2']], $this->firstClaims, 'folder-tief'));
        $this->uploadFile($this->driveSpaceId, 'deep.md', 'deep', $this->firstClaims, ['folderNodeId' => (int)$deepFolder['driveNode']['id']], 'list-deep');

        $subtreeNames = $this->listNames('recursive=1&orderBy=name&folderNodeId=' . $this->nodeIds['ordner 2']);
        $this->assertSame(['tief', 'deep.md', 'inner.txt'], $subtreeNames, 'every node below the folder, folders first; not the folder itself');
        $this->assertSame(['tief', 'inner.txt'], $this->listNames('folderNodeId=' . $this->nodeIds['ordner 2']), 'without recursive: its children');
        $this->assertCount(16, $this->listNames('recursive=1&orderBy=name'), 'recursive without a folder: the whole space');
        $this->assertCount(16, $this->listNames('recursive=1&orderBy=name&folderNodeId=' . $this->rootNodeId()), 'the root\'s subtree is the whole space');

        $subtreeCounts = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?recursive=1&folderNodeId=' . $this->nodeIds['ordner 2'], null, $this->firstClaims));
        $this->assertSame(['TEXT' => 2], array_filter(array_column(static::elements($subtreeCounts['items']), 'count', 'family')), 'familyCounts of the subtree');
        $this->assertSame(1, $subtreeCounts['folderCount']);

        $allFiles = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/search?query=&kinds=FILE&limit=100', null, $this->firstClaims));
        $this->assertCount(13, static::elements($allFiles['driveNodes']), 'no words, kind FILE: every file of the space (what the agent finder sends)');
    }

    public function testIncludeSystemFalseHidesSystemNodesAlsoForManagersAndRecursive(): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "isSystem" = TRUE WHERE "id" = ?', [$this->nodeIds['Ordner 10']]);

        $this->assertContains('Ordner 10', $this->listNames('recursive=1'), 'not given: a manager sees system nodes');
        $this->assertContains('Ordner 10', $this->listNames(''), 'not given, folder listing: the same');
        $this->assertNotContains('Ordner 10', $this->listNames('recursive=1&includeSystem=false'), 'false: hidden in the recursive list');
        $this->assertNotContains('Ordner 10', $this->listNames('includeSystem=false'), 'false: hidden in the folder listing');
        $this->assertNotContains('Ordner 10', $this->listNames('recursive=1&includeSystem=0&folderNodeId=' . $this->rootNodeId()), 'false: hidden in a subtree');

        $withSystem = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?recursive=1', null, $this->firstClaims));
        $withoutSystem = static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts?recursive=1&includeSystem=false', null, $this->firstClaims));
        $this->assertSame($withSystem['folderCount'] - 1, $withoutSystem['folderCount'], 'familyCounts follow includeSystem');
        $this->assertSame(count($this->listNames('recursive=1&includeSystem=false')), $withoutSystem['fileCount'] + $withoutSystem['folderCount']);
    }

    protected function rootNodeId(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "id" FROM "DriveNodes" WHERE "driveSpaceId" = ? AND "parentNodeId" IS NULL',
            [$this->driveSpaceId]
        );
    }

    /** @return string[] the names of one page of C1 with `$query` */
    protected function listNames(string $query, int $limit = 100): array
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?limit=' . $limit . ($query !== '' ? '&' . $query : ''), null, $this->firstClaims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return array_column(static::elements(static::json($response)['driveNodes']), 'name');
    }

    /** @return string[] the names of every page of C1 with `$query`, following `nextCursor` */
    protected function listAllNames(string $query, int $limit = 3): array
    {
        $names = [];
        $cursor = null;
        for ($pageIndex = 0; $pageIndex < 50; $pageIndex++) {
            $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?limit=' . $limit . ($query !== '' ? '&' . $query : '') . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : ''), null, $this->firstClaims);
            $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
            $page = static::json($response);
            array_push($names, ...array_column(static::elements($page['driveNodes']), 'name'));
            $cursor = $page['nextCursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }
        $this->assertSame(count($names), count(array_unique($names)), 'no node twice');
        return $names;
    }

    protected function setBlobState(int $nodeId, string $state, ?string $reasonCode): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveBlobs" SET "state" = ?, "stateReasonCode" = ? WHERE "id" = (SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT COALESCE("currentVersionId", "latestVersionId") FROM "DriveNodes" WHERE "id" = ?))',
            [$state, $reasonCode, $nodeId]
        );
    }
}

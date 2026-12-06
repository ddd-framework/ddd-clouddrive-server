<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * System folders (`systemFolders`: `work` 7 days unscanned, `.agent` no expiry scanned): `includeSystem` of the
 * searches C3 and C4 by the rule of the lists, the expiry and the scan per folder, the repair of unmarked system
 * folders, a move into one and out of one.
 */
class SystemFoldersTest extends ServerApiTestCase
{
    public function testBothDefaultSystemFoldersAreSystemFoldersAtTheRoot(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $settings = static::json($this->callApi('GET', '/api/drive/settings', null, $writer));
        $expiryDaysByName = [];
        foreach (static::elements($settings['systemFolders']) as $systemFolder) {
            $expiryDaysByName[$systemFolder['name']] = $systemFolder['expiryDays'] ?? null;
        }
        $this->assertSame(['work' => 7, '.agent' => null], $expiryDaysByName, 'L2: `.agent` without expiry');

        $agentFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => '.agent'], $writer, 'folder-agent'))['driveNode'];
        $this->assertTrue($agentFolder['isSystem'], 'a leading dot is a valid name, and `.agent` at the root is a system folder');
        $savedPage = $this->uploadFile((int)$space['id'], 'page.html', '<p>saved</p>', $writer, ['folderNodeId' => $agentFolder['id']])['driveNode'];
        $this->assertTrue($savedPage['isSystem'], 'a file in it is a system file');
        $nested = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => '.agent/pages/2026'], $writer, 'path-agent'))['driveNode'];
        $this->assertTrue($nested['isSystem'], 'a path below it, created in one call');
        $notAtRoot = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => 'notes/.agent'], $writer, 'path-notes'))['driveNode'];
        $this->assertFalse($notAtRoot['isSystem'], 'only at the root');
    }

    public function testSearchInOneSpaceFollowsTheRuleOfTheLists(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $manager = static::writerClaims('account:2', ['library'], ['MANAGE']);
        $this->seedSystemAndPlainFiles((int)$space['id'], $writer);

        $search = fn(string $query, array $claims): array => array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?' . $query, null, $claims))['driveNodes']), 'name');
        $this->assertSame(['report.txt'], $search('query=report', $writer), 'not given, without MANAGE: no system node');
        $this->assertEqualsCanonicalizing(['report.txt', 'report-scratch.txt'], $search('query=report', $manager), 'not given, with MANAGE: system nodes too, as in the lists');
        $this->assertSame(['report.txt'], $search('query=report&includeSystem=false', $manager), 'false hides them for a manager');
        $this->assertEqualsCanonicalizing(['report.txt', 'report-scratch.txt'], $search('query=report&includeSystem=true', $writer), 'true shows them');
        // the filtered form of C3 (kinds, an order) takes the same rule
        $this->assertSame(['report.txt'], $search('query=report&kinds=FILE&includeSystem=false', $manager));
        $this->assertEqualsCanonicalizing(['report.txt', 'report-scratch.txt'], $search('query=report&kinds=FILE', $manager));
        $this->assertSame(['report.txt'], $search('query=report&kinds=FILE', $writer));
    }

    public function testSearchAcrossSpacesShowsSystemNodesOnlyWhereTheCallerManages(): void
    {
        $managedSpace = $this->createSpace('managed', ['managed']);
        $writtenSpace = $this->createSpace('written', ['written']);
        $setup = static::userClaims('account:1', [['scopeKeys' => ['managed', 'written'], 'rights' => ['WRITE']]]);
        $this->seedSystemAndPlainFiles((int)$managedSpace['id'], $setup, 'm');
        $this->seedSystemAndPlainFiles((int)$writtenSpace['id'], $setup, 'w');
        $caller = static::userClaims('account:1', [['scopeKeys' => ['managed'], 'rights' => ['MANAGE']], ['scopeKeys' => ['written'], 'rights' => ['WRITE']]]);

        $hits = function (string $query) use ($caller): array {
            $answer = static::json($this->callApi('GET', '/api/drive/search?' . $query, null, $caller));
            $hits = [];
            foreach (static::elements($answer['items']) as $item) {
                $hits[] = $item['driveSpaceId'] . ':' . $item['name'];
            }
            sort($hits);
            return $hits;
        };
        $managedId = (int)$managedSpace['id'];
        $writtenId = (int)$writtenSpace['id'];
        $this->assertSame(
            static::sorted(["{$managedId}:report.txt", "{$managedId}:report-scratch.txt", "{$writtenId}:report.txt"]),
            $hits('query=report&kinds=FILE'),
            'not given: system nodes of the managed space only'
        );
        $this->assertSame(static::sorted(["{$managedId}:report.txt", "{$writtenId}:report.txt"]), $hits('query=report&kinds=FILE&includeSystem=false'));
        $this->assertSame(
            static::sorted(["{$managedId}:report.txt", "{$managedId}:report-scratch.txt", "{$writtenId}:report.txt", "{$writtenId}:report-scratch.txt"]),
            $hits('query=report&kinds=FILE&includeSystem=true')
        );
    }

    public function testEachSystemFolderExpiresByItsOwnDaysAndNullNeverExpires(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $agentFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => '.agent'], $writer, 'folder-agent'))['driveNode'];
        $oldScratch = $this->uploadFile((int)$space['id'], 'old.txt', 'old', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $freshScratch = $this->uploadFile((int)$space['id'], 'fresh.txt', 'fresh', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $oldPage = $this->uploadFile((int)$space['id'], 'page.html', 'page', $writer, ['folderNodeId' => $agentFolder['id']])['driveNode'];
        $plainOld = $this->uploadFile((int)$space['id'], 'plain.txt', 'plain', $writer)['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement(
            'UPDATE "DriveNodes" SET "created" = NOW() - INTERVAL \'400 days\', "updated" = NOW() - INTERVAL \'400 days\' WHERE "id" IN (?, ?, ?)',
            [(int)$oldScratch['id'], (int)$oldPage['id'], (int)$plainOld['id']]
        );
        $connection->executeStatement('UPDATE "DriveNodes" SET "updated" = NOW() - INTERVAL \'6 days\' WHERE "id" = ?', [(int)$freshScratch['id']]);

        $driveMaintenanceService = static::getDriveMaintenanceService();
        $dryRunLines = $driveMaintenanceService->expireSystemFolderFiles(true);
        $this->assertSame([sprintf('would trash system file %d of space %d in "work" (unchanged for 7 days)', $oldScratch['id'], $space['id'])], $dryRunLines);
        $this->assertSame([sprintf('trashed system file %d of space %d in "work" (unchanged for 7 days)', $oldScratch['id'], $space['id'])], $driveMaintenanceService->expireSystemFolderFiles(false));
        $trashedIds = array_map('intval', $connection->fetchFirstColumn('SELECT "id" FROM "DriveNodes" WHERE "trashedAt" IS NOT NULL'));
        $this->assertSame([(int)$oldScratch['id']], $trashedIds, 'the fresh scratch, the page in .agent (no expiry) and a plain file stay');
        $this->assertSame([], $driveMaintenanceService->expireSystemFolderFiles(false));
    }

    public function testMaintenanceMarksSystemFoldersMadeBeforeTheirNameWasConfigured(): void
    {
        $space = $this->createSpace('library', ['library']);
        $external = $this->createSpace('external:drive:1', [], 'externalDrive');
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $subFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'conv-1', 'parentNodeId' => $workFolder['id']], $writer, 'folder-sub'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'draft.txt', 'draft', $writer, ['folderNodeId' => $subFolder['id']])['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'draft-plain.txt', 'plain', $writer)['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // the state of a folder made before `work` was a system folder (or by the 0.9 drive): nothing marked
        $connection->executeStatement('UPDATE "DriveNodes" SET "isSystem" = FALSE WHERE "driveSpaceId" = ?', [(int)$space['id']]);
        $externalRootId = (int)$connection->fetchOne('SELECT "id" FROM "DriveNodes" WHERE "driveSpaceId" = ? AND "parentNodeId" IS NULL', [(int)$external['id']]);
        $connection->executeStatement(
            'INSERT INTO "DriveNodes" ("driveSpaceId", "parentNodeId", "nodeType", "name", "nameSlot", "nameFolded", "isSystem", "isContentUntrusted", "childCount", "created", "updated")
             VALUES (?, ?, \'FOLDER\', \'work\', \'work\', \'work\', FALSE, FALSE, 0, NOW(), NOW())',
            [(int)$external['id'], $externalRootId]
        );
        $writerSearch = fn(): array => array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?query=draft', null, $writer))['driveNodes']), 'name');
        $this->assertEqualsCanonicalizing(['draft.txt', 'draft-plain.txt'], $writerSearch(), 'unmarked: the scratch shows up in a search');

        $driveMaintenanceService = static::getDriveMaintenanceService();
        $expectedLine = sprintf('%%s 3 node(s) in the system folder "work" as system nodes (spaces %d)', $space['id']);
        $this->assertSame([sprintf($expectedLine, 'would mark')], $driveMaintenanceService->markUnmarkedSystemFolderNodes(true));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveNodes" WHERE "isSystem" = TRUE'), 'a dry run changes nothing');
        $this->assertSame([sprintf($expectedLine, 'marked')], $driveMaintenanceService->markUnmarkedSystemFolderNodes(false));
        $markedIds = array_map('intval', $connection->fetchFirstColumn('SELECT "id" FROM "DriveNodes" WHERE "isSystem" = TRUE ORDER BY "id"'));
        $this->assertSame([(int)$workFolder['id'], (int)$subFolder['id'], (int)$scratch['id']], $markedIds, 'the folder and its subtree; not a plain file, not a connected drive\'s folder');
        $this->assertNotContains((int)$plain['id'], $markedIds);
        $this->assertSame([], $driveMaintenanceService->markUnmarkedSystemFolderNodes(false), 'idempotent');
        $this->assertSame(['draft-plain.txt'], $writerSearch(), 'marked: hidden from a search without MANAGE');
    }

    public function testMaintenanceRunMarksBeforeItExpires(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'old.txt', 'old', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveNodes" SET "isSystem" = FALSE, "updated" = NOW() - INTERVAL \'30 days\' WHERE "driveSpaceId" = ?', [(int)$space['id']]);

        $resultLines = static::getDriveMaintenanceService()->runMaintenance(false);
        $this->assertContains(sprintf('marked 2 node(s) in the system folder "work" as system nodes (spaces %d)', $space['id']), $resultLines);
        $this->assertContains(sprintf('trashed system file %d of space %d in "work" (unchanged for 7 days)', $scratch['id'], $space['id']), $resultLines);
    }

    public function testMoveIntoASystemFolderMarksTheNode(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'drafts'], $writer, 'folder-drafts'))['driveNode'];
        $inner = $this->uploadFile((int)$space['id'], 'inner.txt', 'inner', $writer, ['folderNodeId' => $folder['id']])['driveNode'];
        $this->assertFalse($folder['isSystem']);

        $moved = static::json($this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/move', ['targetFolderNodeId' => $workFolder['id']], $writer, 'move-in'))['driveNode'];
        $this->assertTrue($moved['isSystem'], 'moved into work/: a system node');
        $this->assertTrue(static::json($this->callApi('GET', '/api/drive/nodes/' . $inner['id'], null, $writer))['driveNode']['isSystem'], 'with what lies below it');
        $this->assertFalse($this->findBlobOfNode((int)$inner['id'])['isScanSkipped'], 'its content was scanned before: nothing to do');

        $renamed = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'agent-notes'], $writer, 'folder-notes'))['driveNode'];
        $renamedToSystem = static::json($this->callApi('POST', '/api/drive/nodes/' . $renamed['id'] . '/move', ['name' => '.agent'], $writer, 'rename-agent'))['driveNode'];
        $this->assertTrue($renamedToSystem['isSystem'], 'a root folder renamed to a system folder name becomes one');
    }

    public function testEachSystemFolderScansByItsOwnOption(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $settings = static::json($this->callApi('GET', '/api/drive/settings', null, $writer));
        $scanByName = [];
        foreach (static::elements($settings['systemFolders']) as $systemFolder) {
            $scanByName[$systemFolder['name']] = $systemFolder['scan'];
        }
        $this->assertSame(['work' => false, '.agent' => true], $scanByName, 'L2 names the scan option');

        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $agentPath = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folderPaths', ['path' => '.agent/web/example.org'], $writer, 'path-agent'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $download = $this->uploadFile((int)$space['id'], 'download.html', 'download', $writer, ['folderNodeId' => $agentPath['id']])['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'plain', $writer)['driveNode'];

        $this->assertTrue($this->findBlobOfNode((int)$scratch['id'])['isScanSkipped'], 'work/: released without a scan');
        $this->assertFalse($this->findBlobOfNode((int)$download['id'])['isScanSkipped'], '.agent/ (any depth): scanned like a person\'s file');
        $this->assertFalse($this->findBlobOfNode((int)$plain['id'])['isScanSkipped'], 'an ordinary place: scanned');
        $this->assertTrue($download['isSystem'], 'scanned, still hidden');
    }

    public function testAnUnscannedBlobIsNeverReusedForTheSameContentElsewhere(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'same.txt', 'the same bytes', $writer, ['folderNodeId' => $workFolder['id']], 'w')['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'same.txt', 'the same bytes', $writer, [], 'p')['driveNode'];
        $scratchBlob = $this->findBlobOfNode((int)$scratch['id']);
        $plainBlob = $this->findBlobOfNode((int)$plain['id']);
        $this->assertNotSame($scratchBlob['id'], $plainBlob['id'], 'equal content: the person\'s file gets its own, scanned blob');
        $this->assertFalse($plainBlob['isScanSkipped']);

        $copy = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/copy', ['driveNodeIds' => [(int)$scratch['id']], 'targetFolderNodeId' => (int)$space['rootNodeId'], 'copyNameTemplate' => '%name% copy'], $writer, 'copy-out'));
        $copiedNodeId = (int)static::elements($copy['result']['items'])[0]['driveNodeId'];
        $copiedBlob = $this->findBlobOfNode($copiedNodeId);
        $this->assertFalse($copiedBlob['isScanSkipped'], 'a copy out of work/ is scanned, never the unscanned blob');
        $this->assertNotSame($scratchBlob['id'], $copiedBlob['id']);
    }

    public function testMoveOutOfASystemFolderUnmarksAndScansWhatWasNeverScanned(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $result = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'result', 'parentNodeId' => $workFolder['id']], $writer, 'folder-result'))['driveNode'];
        $report = $this->uploadFile((int)$space['id'], 'report.txt', 'the report', $writer, ['folderNodeId' => $result['id']])['driveNode'];
        $loose = $this->uploadFile((int)$space['id'], 'loose.txt', 'a loose file', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertTrue($report['isSystem']);
        $this->assertTrue($this->findBlobOfNode((int)$report['id'])['isScanSkipped']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveNodes" SET "expiresAt" = NOW() + INTERVAL \'7 days\' WHERE "id" = ?', [(int)$report['id']]);
        // a blob ingested by 0.4.0 or older: not recorded, treated as unscanned
        $connection->executeStatement('UPDATE "DriveBlobs" SET "isScanSkipped" = NULL WHERE "id" = ?', [$this->findBlobOfNode((int)$loose['id'])['id']]);

        $moved = static::json($this->callApi('POST', '/api/drive/nodes/' . $result['id'] . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-out'))['driveNode'];
        $this->assertFalse($moved['isSystem'], 'moved out: an ordinary folder');
        $movedReport = static::json($this->callApi('GET', '/api/drive/nodes/' . $report['id'], null, $writer))['driveNode'];
        $this->assertFalse($movedReport['isSystem'], 'with what lies below it');
        $this->assertNull($movedReport['expiresAt'] ?? null, 'it no longer expires');
        $reportBlob = $this->findBlobOfNode((int)$report['id']);
        $this->assertFalse($reportBlob['isScanSkipped'], 'its content went through the scan (synchronous ingest in the suite)');
        $this->assertSame('RELEASED', $reportBlob['state']);
        $releasedEvents = (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "driveNodeId" = ? AND "eventType" = \'RELEASED\'', [(int)$report['id']]);
        $this->assertSame(2, $releasedEvents, 'released again after the scan, like a fresh upload');
        $writerSearch = array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?query=report', null, $writer))['driveNodes']), 'name');
        $this->assertSame(['report.txt'], $writerSearch, 'shown in a search without MANAGE');

        $movedLoose = static::json($this->callApi('POST', '/api/drive/nodes/' . $loose['id'] . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-loose'))['driveNode'];
        $this->assertFalse($movedLoose['isSystem']);
        $this->assertFalse($this->findBlobOfNode((int)$loose['id'])['isScanSkipped'], 'an unrecorded blob is scanned too');

        $expiredLines = static::getDriveMaintenanceService()->expireSystemFolderFiles(false);
        $this->assertSame([], $expiredLines);
    }

    public function testRenamingWorkToAgentScansItsContent(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'page.html', 'page', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertTrue($this->findBlobOfNode((int)$scratch['id'])['isScanSkipped']);

        $renamed = static::json($this->callApi('POST', '/api/drive/nodes/' . $workFolder['id'] . '/move', ['name' => '.agent'], $writer, 'rename-agent'))['driveNode'];
        $this->assertTrue($renamed['isSystem'], 'still a system folder');
        $this->assertFalse($this->findBlobOfNode((int)$scratch['id'])['isScanSkipped'], 'into a folder with `scan`: its content is scanned now');
    }

    /**
     * The row of the blob the node's newest version lies on
     *
     * @return array<string, mixed>
     */
    protected function findBlobOfNode(int $driveNodeId): array
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "blob"."id", "blob"."state", "blob"."isScanSkipped" FROM "DriveBlobs" "blob"
                JOIN "DriveFileVersions" "version" ON "version"."driveBlobId" = "blob"."id"
                JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id"
             WHERE "node"."id" = ?',
            [$driveNodeId]
        );
        $this->assertIsArray($row, 'the node has a blob');
        $row['id'] = (int)$row['id'];
        $row['isScanSkipped'] = $row['isScanSkipped'] === null ? null : (bool)$row['isScanSkipped'];
        return $row;
    }

    /**
     * `report.txt` at the root and `report-scratch.txt` in `work/` of the space
     *
     * @param array<string, mixed> $claims
     */
    protected function seedSystemAndPlainFiles(int $driveSpaceId, array $claims, string $keyPrefix = 'seed'): void
    {
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/folders', ['name' => 'work'], $claims, $keyPrefix . '-folder-work'))['driveNode'];
        $this->assertTrue($workFolder['isSystem']);
        $this->uploadFile($driveSpaceId, 'report.txt', 'plain', $claims, [], $keyPrefix);
        $this->uploadFile($driveSpaceId, 'report-scratch.txt', 'scratch', $claims, ['folderNodeId' => $workFolder['id']], $keyPrefix);
    }

    /**
     * @param string[] $values
     * @return string[]
     */
    protected static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    protected static function getDriveMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}

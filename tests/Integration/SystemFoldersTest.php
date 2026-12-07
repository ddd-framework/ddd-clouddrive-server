<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\FailingTestDriveMalwareScanner;
use DDD\Tests\CloudDriveServer\Support\LimitReportingTestDriveMalwareScanner;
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
        $this->assertTrue($this->findBlobOfNode((int)$inner['id'])['isScanRecorded'], 'its content was scanned before: nothing to do');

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

        $this->assertFalse($this->findBlobOfNode((int)$scratch['id'])['isScanRecorded'], 'work/: released without a scan (no scanLimitBytes)');
        $this->assertSame('RELEASED', $this->findBlobOfNode((int)$scratch['id'])['state']);
        $this->assertTrue($this->findBlobOfNode((int)$download['id'])['isScanRecorded'], '.agent/ (any depth): scanned like a person\'s file');
        $this->assertTrue($this->findBlobOfNode((int)$plain['id'])['isScanRecorded'], 'an ordinary place: scanned');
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
        $this->assertTrue($plainBlob['isScanRecorded']);

        $copy = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/copy', ['driveNodeIds' => [(int)$scratch['id']], 'targetFolderNodeId' => (int)$space['rootNodeId'], 'copyNameTemplate' => '%name% copy'], $writer, 'copy-out'));
        $copiedNodeId = (int)static::elements($copy['result']['items'])[0]['driveNodeId'];
        $copiedBlob = $this->findBlobOfNode($copiedNodeId);
        $this->assertTrue($copiedBlob['isScanRecorded'], 'a copy out of work/ is scanned, never the unscanned blob');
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
        $this->assertFalse($this->findBlobOfNode((int)$report['id'])['isScanRecorded']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveNodes" SET "expiresAt" = NOW() + INTERVAL \'7 days\' WHERE "id" = ?', [(int)$report['id']]);

        $moved = static::json($this->callApi('POST', '/api/drive/nodes/' . $result['id'] . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-out'))['driveNode'];
        $this->assertFalse($moved['isSystem'], 'moved out: an ordinary folder');
        $movedReport = static::json($this->callApi('GET', '/api/drive/nodes/' . $report['id'], null, $writer))['driveNode'];
        $this->assertFalse($movedReport['isSystem'], 'with what lies below it');
        $this->assertNull($movedReport['expiresAt'] ?? null, 'it no longer expires');
        $reportBlob = $this->findBlobOfNode((int)$report['id']);
        $this->assertTrue($reportBlob['isScanRecorded'], 'its content went through the scan (synchronous ingest in the suite)');
        $this->assertSame('RELEASED', $reportBlob['state']);
        $releasedEvents = (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "driveNodeId" = ? AND "eventType" = \'RELEASED\'', [(int)$report['id']]);
        $this->assertSame(2, $releasedEvents, 'released again after the scan, like a fresh upload');
        $writerSearch = array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?query=report', null, $writer))['driveNodes']), 'name');
        $this->assertSame(['report.txt'], $writerSearch, 'shown in a search without MANAGE');

        $movedLoose = static::json($this->callApi('POST', '/api/drive/nodes/' . $loose['id'] . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-loose'))['driveNode'];
        $this->assertFalse($movedLoose['isSystem']);
        $this->assertTrue($this->findBlobOfNode((int)$loose['id'])['isScanRecorded'], 'a single file is scanned too');

        $expiredLines = static::getDriveMaintenanceService()->expireSystemFolderFiles(false);
        $this->assertSame([], $expiredLines);
    }

    public function testRenamingWorkToAgentScansItsContent(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'page.html', 'page', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertFalse($this->findBlobOfNode((int)$scratch['id'])['isScanRecorded']);

        $renamed = static::json($this->callApi('POST', '/api/drive/nodes/' . $workFolder['id'] . '/move', ['name' => '.agent'], $writer, 'rename-agent'))['driveNode'];
        $this->assertTrue($renamed['isSystem'], 'still a system folder');
        $this->assertTrue($this->findBlobOfNode((int)$scratch['id'])['isScanRecorded'], 'into a folder with `scan`: its content is scanned now');
    }

    public function testContentOfAThirdPartyIsScannedInAFolderWithoutTheScan(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        // what the client's browser file sink sends with a web download (F5 `isContentUntrusted`): the server scans it
        // whatever folder the client chose, also when its settings were stale or the folder is no longer configured
        $download = $this->uploadFile((int)$space['id'], 'download.html', '<p>from the web</p>', $writer, ['folderNodeId' => $workFolder['id'], 'fileWrite' => ['isContentUntrusted' => true]])['driveNode'];
        $this->assertTrue((bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "isContentUntrusted" FROM "DriveFileVersions" WHERE "driveNodeId" = ?', [(int)$download['id']]));
        $this->assertTrue($this->findBlobOfNode((int)$download['id'])['isScanRecorded'], 'scanned in work/');
        $sandboxFile = $this->uploadFile((int)$space['id'], 'notes.txt', 'the sandbox\'s own scratch', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertFalse($this->findBlobOfNode((int)$sandboxFile['id'])['isScanRecorded'], 'the owner\'s own scratch stays unscanned');

        // a folder removed from `systemFolders` keeps its files system: a system node below no configured folder is
        // not scanned, a third party's content still is
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "name" = \'retired\', "nameSlot" = \'retired\', "nameFolded" = \'retired\' WHERE "id" = ?', [(int)$workFolder['id']]);
        $retiredDownload = $this->uploadFile((int)$space['id'], 'later.html', '<p>later from the web</p>', $writer, ['folderNodeId' => $workFolder['id'], 'fileWrite' => ['isContentUntrusted' => true]])['driveNode'];
        $this->assertTrue($retiredDownload['isSystem']);
        $this->assertTrue($this->findBlobOfNode((int)$retiredDownload['id'])['isScanRecorded']);
    }

    public function testAReleasedBlobWithoutAScanRecordIsNeverReused(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $legacy = $this->uploadFile((int)$space['id'], 'legacy.txt', 'bytes of an old blob', $writer)['driveNode'];
        $legacyBlob = $this->findBlobOfNode((int)$legacy['id']);
        // a blob of 0.4.0 released unscanned in work/ and moved out there, or of a scanner that reports no limit:
        // RELEASED, outside any system folder, nothing records its scan
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$legacyBlob['id']]);

        $fresh = $this->uploadFile((int)$space['id'], 'fresh.txt', 'bytes of an old blob', $writer)['driveNode'];
        $freshBlob = $this->findBlobOfNode((int)$fresh['id']);
        $this->assertNotSame($legacyBlob['id'], $freshBlob['id'], 'equal content: never the blob without a scan record');
        $this->assertTrue($freshBlob['isScanRecorded']);
        $again = $this->uploadFile((int)$space['id'], 'again.txt', 'bytes of an old blob', $writer)['driveNode'];
        $this->assertSame($freshBlob['id'], $this->findBlobOfNode((int)$again['id'])['id'], 'a blob with the record is reused');
    }

    public function testAMoveIntoASystemFolderRestartsItsExpiryClock(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $agentFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => '.agent'], $writer, 'folder-agent'))['driveNode'];
        $subFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'sub', 'parentNodeId' => $workFolder['id']], $writer, 'folder-sub'))['driveNode'];
        $old = $this->uploadFile((int)$space['id'], 'old.txt', 'an old file', $writer)['driveNode'];
        $kept = $this->uploadFile((int)$space['id'], 'kept.txt', 'kept by the agent', $writer, ['folderNodeId' => $agentFolder['id']])['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $ageBack = 'UPDATE "DriveNodes" SET "created" = NOW() - INTERVAL \'30 days\', "updated" = NOW() - INTERVAL \'30 days\' WHERE "id" = ?';
        $connection->executeStatement($ageBack, [(int)$old['id']]);
        $connection->executeStatement($ageBack, [(int)$kept['id']]);

        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $old['id'] . '/move', ['targetFolderNodeId' => $workFolder['id']], $writer, 'move-old')->getStatusCode());
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $kept['id'] . '/move', ['targetFolderNodeId' => $workFolder['id']], $writer, 'move-kept')->getStatusCode());
        $this->assertSame([], static::getDriveMaintenanceService()->expireSystemFolderFiles(false), 'from outside and from .agent/ (no expiry): their age in work/ starts with the move');
        $isRecent = 'SELECT "updated" > NOW() - INTERVAL \'1 minute\' FROM "DriveNodes" WHERE "id" = ?';
        $this->assertTrue((bool)$connection->fetchOne($isRecent, [(int)$old['id']]));
        $this->assertTrue((bool)$connection->fetchOne($isRecent, [(int)$kept['id']]));

        // a move inside the same system folder keeps the clock
        $connection->executeStatement($ageBack, [(int)$old['id']]);
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $old['id'] . '/move', ['targetFolderNodeId' => $subFolder['id']], $writer, 'move-inside')->getStatusCode());
        $this->assertContains(sprintf('trashed system file %d of space %d in "work" (unchanged for 7 days)', $old['id'], $space['id']), static::getDriveMaintenanceService()->expireSystemFolderFiles(false));
    }

    public function testTheMoveOutAndItsRequeueRollBackTogether(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $driveNodesService = static::getDriveNodesService();
        $driveAfterCommitService = static::getDriveAfterCommitService();
        $connection = EntityManagerFactory::getInstance()->getConnection();

        $connection->beginTransaction();
        try {
            DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), function () use ($driveNodesService, $scratch, $space): void {
                $scratchNode = $driveNodesService->find((int)$scratch['id'], false);
                $rootNode = $driveNodesService->find((int)$space['rootNodeId'], false);
                $this->assertInstanceOf(DriveNode::class, $scratchNode);
                $driveNodesService->moveNode($scratchNode, $rootNode, null);
            });
            $this->assertSame('PENDING', $this->findBlobOfNode((int)$scratch['id'])['state'], 'put back into the scan inside the move\'s transaction');
            $this->assertTrue($driveAfterCommitService->hasPending(), 'its ingest waits for the commit');
        } finally {
            $connection->rollBack();
            $driveAfterCommitService->discardPending();
        }
        $this->assertTrue((bool)$connection->fetchOne('SELECT "isSystem" FROM "DriveNodes" WHERE "id" = ?', [(int)$scratch['id']]), 'rolled back: still in work/');
        $scratchBlob = $this->findBlobOfNode((int)$scratch['id']);
        $this->assertSame('RELEASED', $scratchBlob['state'], 'rolled back with the move');
        $this->assertFalse($scratchBlob['isScanRecorded']);
    }

    public function testAFailedIngestAfterAMoveOutLeavesTheMoveSavedForTheMaintenance(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $driveMalwareScannersService = static::getDriveMalwareScannersService();
        $driveMalwareScannersService->setDriveMalwareScanners([new FailingTestDriveMalwareScanner()]);
        try {
            $move = $this->callApi('POST', '/api/drive/nodes/' . $scratch['id'] . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-out');
        } finally {
            $driveMalwareScannersService->setDriveMalwareScanners([new LimitReportingTestDriveMalwareScanner()]);
        }
        $this->assertSame(200, $move->getStatusCode(), 'the ingest after the commit failed; the move stands: ' . $move->getContent());
        $this->assertFalse(static::json($move)['driveNode']['isSystem']);
        $scratchBlob = $this->findBlobOfNode((int)$scratch['id']);
        $this->assertSame('PENDING', $scratchBlob['state'], 'nobody reads it until a scan released it');

        // the maintenance's lost-ingest pass sends it again once it waited longer than staleIngestMinutes
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveBlobs" SET "updated" = NOW() - INTERVAL \'1 hour\' WHERE "id" = ?', [$scratchBlob['id']]);
        $resultLines = implode("\n", static::getDriveMaintenanceService()->reingestStaleVersions(false));
        $this->assertStringContainsString('dispatched the ingest of version', $resultLines);
    }

    /**
     * The row of the blob the node's newest version lies on
     *
     * @return array<string, mixed>
     */
    protected function findBlobOfNode(int $driveNodeId): array
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "blob"."id", "blob"."state", "blob"."scanLimitBytes" FROM "DriveBlobs" "blob"
                JOIN "DriveFileVersions" "version" ON "version"."driveBlobId" = "blob"."id"
                JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id"
             WHERE "node"."id" = ?',
            [$driveNodeId]
        );
        $this->assertIsArray($row, 'the node has a blob');
        $row['id'] = (int)$row['id'];
        // the record of the scan: the scanner's limit; null = released without a scan, or a scan nothing records
        $row['isScanRecorded'] = $row['scanLimitBytes'] !== null;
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

    protected static function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected static function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }

    protected static function getDriveMalwareScannersService(): DriveMalwareScannersService
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        return $driveMalwareScannersService;
    }

    protected static function getDriveMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}

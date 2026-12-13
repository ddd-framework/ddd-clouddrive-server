<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionHandler;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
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
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use Symfony\Component\Process\Process;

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
        // scanned (the safer default), a third party's content as well
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "name" = \'retired\', "nameSlot" = \'retired\', "nameFolded" = \'retired\' WHERE "id" = ?', [(int)$workFolder['id']]);
        $retiredDownload = $this->uploadFile((int)$space['id'], 'later.html', '<p>later from the web</p>', $writer, ['folderNodeId' => $workFolder['id'], 'fileWrite' => ['isContentUntrusted' => true]])['driveNode'];
        $this->assertTrue($retiredDownload['isSystem']);
        $this->assertTrue($this->findBlobOfNode((int)$retiredDownload['id'])['isScanRecorded']);
        $retiredScratch = $this->uploadFile((int)$space['id'], 'later-notes.txt', 'the owner\'s scratch below a retired folder', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertTrue($retiredScratch['isSystem']);
        $this->assertTrue($this->findBlobOfNode((int)$retiredScratch['id'])['isScanRecorded'], 'below a folder no longer configured: scanned');
    }

    /**
     * The reviewer's sequence: a file written into `work/` with the asynchronous ingest, moved out before the worker
     * ran (the move finds the blob PENDING and puts nothing back into the scan), then the worker runs the message the
     * write dispatched (`isScanned` false). The ingest decides when it runs: the file lies outside `work/`, so it is
     * scanned; never RELEASED without a scan record.
     */
    public function testAFileMovedOutOfWorkBeforeItsAsynchronousIngestRanIsScanned(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $writeResult = $this->writeIntoFolderWithAsynchronousIngest((int)$space['id'], (int)$workFolder['id'], 'scratch.txt', 'written by the sandbox');
        $scratchNodeId = (int)$writeResult->driveNode->id;
        $this->assertSame('PENDING', $this->findBlobOfNode($scratchNodeId)['state'], 'the ingest waits in the queue');
        $queuedMessage = $this->findQueuedIngestMessage((int)$writeResult->driveFileVersion->id);
        $this->assertFalse($queuedMessage->isScanned, 'the write in work/ asked for no scan');

        $move = $this->callApi('POST', '/api/drive/nodes/' . $scratchNodeId . '/move', ['targetFolderNodeId' => (int)$space['rootNodeId']], $writer, 'move-out');
        $this->assertSame(200, $move->getStatusCode(), (string)$move->getContent());
        $this->assertFalse(static::json($move)['driveNode']['isSystem']);
        $this->assertSame('PENDING', $this->findBlobOfNode($scratchNodeId)['state'], 'still waiting for its ingest');

        (new DriveIngestVersionHandler())($queuedMessage);
        $scratchBlob = $this->findBlobOfNode($scratchNodeId);
        $this->assertContains($scratchBlob['state'], ['RELEASED', 'BLOCKED']);
        $this->assertTrue($scratchBlob['isScanRecorded'], 'scanned: never RELEASED with a null scanLimitBytes outside work/');
    }

    /**
     * A blob of 0.4.0 shared by the dedup between a file in `work/` and a file outside: an ingest asked for by the
     * `work/` file without the scan still scans it, because another node shows it where scanning is required.
     */
    public function testAnIngestScansABlobAnotherFileShowsOutsideWork(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'the person\'s file', $writer)['driveNode'];
        $writeResult = $this->writeIntoFolderWithAsynchronousIngest((int)$space['id'], (int)$workFolder['id'], 'scratch.txt', 'the shared bytes of 0.4.0');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $scratchBlobId = (int)$writeResult->driveFileVersion->driveBlobId;
        // as 0.4.0 left it: the person's file points at the same (not yet ingested) blob as the scratch file
        $connection->executeStatement('UPDATE "DriveFileVersions" SET "driveBlobId" = ? WHERE "driveNodeId" = ?', [$scratchBlobId, (int)$plain['id']]);

        (new DriveIngestVersionHandler())($this->findQueuedIngestMessage((int)$writeResult->driveFileVersion->id));
        $sharedBlob = $connection->fetchAssociative('SELECT "state", "scanLimitBytes" FROM "DriveBlobs" WHERE "id" = ?', [$scratchBlobId]);
        $this->assertSame('RELEASED', $sharedBlob['state']);
        $this->assertNotNull($sharedBlob['scanLimitBytes'], 'scanned: the person\'s file shows it outside work/');
    }

    public function testACopyKeepsTheThirdPartyMarkOfItsSource(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $download = $this->uploadFile((int)$space['id'], 'download.html', '<p>from the web</p>', $writer, ['fileWrite' => ['isContentUntrusted' => true]])['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $isUntrustedSql = 'SELECT "version"."isContentUntrusted" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?';

        // F7 into work/, the caller sends no mark
        $copyResponse = $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/copies', ['sourceDriveNodeId' => (int)$download['id'], 'targetFolderNodeId' => (int)$workFolder['id'], 'name' => 'f7-copy.html'], $writer, 'copy-f7');
        $this->assertSame(200, $copyResponse->getStatusCode(), (string)$copyResponse->getContent());
        $f7CopyNodeId = (int)static::json($copyResponse)['driveNode']['id'];
        $this->assertTrue((bool)$connection->fetchOne($isUntrustedSql, [$f7CopyNodeId]), 'F7: the copy keeps the mark');
        $this->assertTrue($this->findBlobOfNode($f7CopyNodeId)['isScanRecorded']);

        // the copy of nodes into work/
        $copy = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/copy', ['driveNodeIds' => [(int)$download['id']], 'targetFolderNodeId' => (int)$workFolder['id'], 'copyNameTemplate' => '%name% copy'], $writer, 'copy-nodes'));
        $nodesCopyNodeId = (int)static::elements($copy['result']['items'])[0]['driveNodeId'];
        $this->assertTrue((bool)$connection->fetchOne($isUntrustedSql, [$nodesCopyNodeId]), 'the node copy keeps the mark');
        $this->assertTrue($this->findBlobOfNode($nodesCopyNodeId)['isScanRecorded']);
    }

    /**
     * The 0.4.0 leftovers: RELEASED blobs without a scan record that a person can read are put back into the scan by
     * `app:drive:maintain` (dry run lists them); a blob only `work/` shows is left alone; a second run finds nothing.
     */
    public function testMaintenanceScansReleasedBlobsWithoutAScanRecordShownOutsideWork(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'released by 0.4.0', $writer)['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch of the agent', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $plainBlob = $this->findBlobOfNode((int)$plain['id']);
        $scratchBlob = $this->findBlobOfNode((int)$scratch['id']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$plainBlob['id']]);
        $this->assertFalse($scratchBlob['isScanRecorded']);
        $maintenance = static::getDriveMaintenanceService();

        $dryRunLines = implode("\n", $maintenance->scanReleasedBlobsWithoutScanRecord(true));
        $this->assertStringContainsString(sprintf('would put blob %d of space %d back into the scan', $plainBlob['id'], $space['id']), $dryRunLines);
        $this->assertStringNotContainsString(sprintf('blob %d ', $scratchBlob['id']), $dryRunLines, 'work/ only: left alone');
        $this->assertSame('RELEASED', $this->findBlobOfNode((int)$plain['id'])['state'], 'the dry run changes nothing');

        $runLines = implode("\n", $maintenance->scanReleasedBlobsWithoutScanRecord(false));
        $this->assertStringContainsString(sprintf('put blob %d of space %d back into the scan', $plainBlob['id'], $space['id']), $runLines);
        $this->assertStringContainsString('dispatched 1 ingest message(s) with the scan', $runLines);
        $this->assertSame('PENDING', $this->findBlobOfNode((int)$plain['id'])['state'], 'scan pending until the worker scanned it');
        $this->assertSame('RELEASED', $this->findBlobOfNode((int)$scratch['id'])['state']);
        $this->assertSame([], $maintenance->scanReleasedBlobsWithoutScanRecord(false), 'idempotent: nothing more to do');

        (new DriveIngestVersionHandler())($this->findQueuedIngestMessage((int)$connection->fetchOne('SELECT "latestVersionId" FROM "DriveNodes" WHERE "id" = ?', [(int)$plain['id']])));
        $this->assertTrue($this->findBlobOfNode((int)$plain['id'])['isScanRecorded'], 'scanned by the worker');
    }

    /**
     * Writes a file through the service with the asynchronous ingest: the bytes go up as a person's upload does, the
     * ingest message waits in the queue `drive_ingest` (nothing consumes it in the suite)
     */
    protected function writeIntoFolderWithAsynchronousIngest(int $driveSpaceId, int $folderNodeId, string $name, string $content): DriveFileWriteResult
    {
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/uploads', ['sizeBytes' => strlen($content), 'contentType' => 'text/plain', 'fileName' => $name], $writer, 'async-reserve-' . $name))['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $put = $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
            $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        }
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $driveNodesService = static::getDriveNodesService();
        $driveFileWriteResult = DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), function () use ($driveBlobsService, $driveVersionsService, $driveNodesService, $reservation, $folderNodeId, $name): DriveFileWriteResult {
            $driveBlob = $driveBlobsService->find((int)$reservation['driveBlobId'], false);
            $folderNode = $driveNodesService->find($folderNodeId, false);
            $this->assertInstanceOf(DriveBlob::class, $driveBlob);
            $this->assertInstanceOf(DriveNode::class, $folderNode);
            return $driveVersionsService->writeUploadedFile($driveBlob, $folderNode, $name, null, null, false, true);
        });
        $this->assertInstanceOf(DriveFileWriteResult::class, $driveFileWriteResult);
        $this->assertNotNull($driveFileWriteResult->driveFileVersion);
        return $driveFileWriteResult;
    }

    /** The ingest message of a version as it was dispatched, read back from the queue (`drive_ingest` or `drive_ingest_bulk`) */
    protected function findQueuedIngestMessage(int $driveFileVersionId): DriveIngestVersionMessage
    {
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "body", "headers" FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE "queue_name" IN (?, ?) ORDER BY "id" DESC',
            [DriveIngestVersionHandler::TRANSPORT, DriveIngestVersionHandler::BULK_TRANSPORT]
        );
        foreach ($rows as $row) {
            $envelope = (new DriveQueueSerializer())->decode(['body' => $row['body'], 'headers' => json_decode((string)$row['headers'], true) ?? []]);
            $message = $envelope->getMessage();
            if ($message instanceof DriveIngestVersionMessage && $message->driveFileVersionId === $driveFileVersionId) {
                return $message;
            }
        }
        $this->fail(sprintf('No queued ingest message for version %d.', $driveFileVersionId));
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

    public function testAMoveOrRenameKeepsTheLastChangeOfTheNode(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $archiveFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'archive'], $writer, 'folder-archive'))['driveNode'];
        $report = $this->uploadFile((int)$space['id'], 'report.txt', 'a report', $writer)['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveNodes" SET "created" = NOW() - INTERVAL \'30 days\', "updated" = NOW() - INTERVAL \'20 days\' WHERE "id" = ?', [(int)$report['id']]);
        $lastChange = $connection->fetchOne('SELECT "updated" FROM "DriveNodes" WHERE "id" = ?', [(int)$report['id']]);

        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $report['id'] . '/move', ['targetFolderNodeId' => $archiveFolder['id']], $writer, 'move-report')->getStatusCode());
        $this->assertSame($lastChange, $connection->fetchOne('SELECT "updated" FROM "DriveNodes" WHERE "id" = ?', [(int)$report['id']]), 'a move is no change of the file');
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $report['id'] . '/move', ['name' => 'report-2025.txt'], $writer, 'rename-report')->getStatusCode());
        $this->assertSame('report-2025.txt', $connection->fetchOne('SELECT "name" FROM "DriveNodes" WHERE "id" = ?', [(int)$report['id']]));
        $this->assertSame($lastChange, $connection->fetchOne('SELECT "updated" FROM "DriveNodes" WHERE "id" = ?', [(int)$report['id']]), 'nor is a rename');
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
     * The write skew of a move out: a blob of 0.4.0 shared by two files in `work/`; the worker ingests it for one of
     * them without the scan while the other is moved out. The move reads the blob as PENDING (nothing to put back),
     * the worker reads both files as still in `work/` (no scan) and releases: neither sees the other's write, and the
     * moved file would show an unscanned blob outside `work/`. The move locks the rows of its blobs without a scan
     * record (also a PENDING one) and the worker's check after a release without the scan takes the same lock: the
     * worker (its own process) waits for the move's commit, then sees the moved file and puts the blob back into the scan.
     * The move is held at the moment it decided what to put back (before its change event, whose lock of the space row
     * would otherwise make the worker wait as well, but only for the rest of the move: the window between the two).
     */
    public function testAMoveOutCommittingWhileTheWorkerReleasesNeverLeavesTheBlobUnscanned(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $writeResult = $this->writeIntoFolderWithAsynchronousIngest((int)$space['id'], (int)$workFolder['id'], 'scratch.txt', 'the shared bytes of 0.4.0');
        $this->assertFalse($this->findQueuedIngestMessage((int)$writeResult->driveFileVersion->id)->isScanned, 'the write in work/ asked for no scan');
        $sharedBlobId = (int)$writeResult->driveFileVersion->driveBlobId;
        $other = $this->uploadFile((int)$space['id'], 'other.txt', 'another scratch file', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // as 0.4.0's dedup left it: the other file of work/ shows the same (not yet ingested) blob
        $connection->executeStatement('UPDATE "DriveFileVersions" SET "driveBlobId" = ? WHERE "driveNodeId" = ?', [$sharedBlobId, (int)$other['id']]);
        $driveNodesService = static::getDriveNodesService();
        $observerConnection = static::createDirectConnection();
        $worker = null;

        $connection->beginTransaction();
        try {
            // the move up to its decision what goes back into the scan (`writeMovedNode()`: the node, then the unmark)
            $connection->executeStatement('UPDATE "DriveNodes" SET "parentNodeId" = ? WHERE "id" = ?', [(int)$space['rootNodeId'], (int)$other['id']]);
            $otherNode = $driveNodesService->find((int)$other['id'], false);
            $this->assertInstanceOf(DriveNode::class, $otherNode);
            $driveNodesService->unmarkSubtreeLeavingSystemFolder($otherNode);
            $this->assertSame('PENDING', $this->findBlobOfNode((int)$other['id'])['state'], 'the move found the blob PENDING: nothing to put back');
            $worker = $this->startIngestWorker();
            $this->assertTrue(static::waitForABackendWaitingForALock($observerConnection, $worker), 'the worker\'s release waits for the move\'s lock of the blob: ' . $worker->getOutput() . $worker->getErrorOutput());
        } finally {
            $connection->commit();
            static::getDriveAfterCommitService()->runPending();
            $observerConnection->close();
        }
        $worker->wait();
        $this->assertSame(0, $worker->getExitCode(), $worker->getOutput() . $worker->getErrorOutput());
        $sharedBlob = $this->findBlobOfNode((int)$other['id']);
        $this->assertSame($sharedBlobId, $sharedBlob['id']);
        $this->assertFalse($sharedBlob['state'] === 'RELEASED' && !$sharedBlob['isScanRecorded'], 'never readable unscanned outside work/');
        $this->assertSame('PENDING', $sharedBlob['state'], 'the worker\'s check put it back into the scan');
        $otherVersionId = (int)$connection->fetchOne('SELECT "latestVersionId" FROM "DriveNodes" WHERE "id" = ?', [(int)$other['id']]);
        $this->assertTrue($this->findQueuedIngestMessage($otherVersionId)->isScanned, 'its ingest with the scan (by the moved file\'s version) waits in the queue');
    }

    public function testAFileOfWorkRestoredToTheRootLeavesTheSystemFolderAndIsScanned(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch of the agent', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $this->assertFalse($this->findBlobOfNode((int)$scratch['id'])['isScanRecorded']);
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $scratch['id'] . '/trash', null, $writer, 'trash-scratch')->getStatusCode());
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $workFolder['id'] . '/trash', null, $writer, 'trash-work')->getStatusCode());

        $restore = $this->callApi('POST', '/api/drive/nodes/' . $scratch['id'] . '/restore', null, $writer, 'restore-scratch');
        $this->assertSame(200, $restore->getStatusCode(), (string)$restore->getContent());
        $restored = static::json($restore)['driveNode'];
        $this->assertSame((int)$space['rootNodeId'], (int)$restored['parentNodeId'], 'its folder is in the trash: restored to the root');
        $this->assertFalse($restored['isSystem'], 'out of its system folder: an ordinary file');
        $this->assertNull($restored['expiresAt'] ?? null);
        $this->assertTrue($this->findBlobOfNode((int)$scratch['id'])['isScanRecorded'], 'scanned like after a move out (synchronous ingest in the suite)');
    }

    public function testARestoreScansABlobWithoutAScanRecordWhereContentIsScannedAndLeavesWorkAlone(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $workFolder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'work'], $writer, 'folder-work'))['driveNode'];
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'papers'], $writer, 'folder-papers'))['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'released by 0.4.0', $writer, ['folderNodeId' => $folder['id']])['driveNode'];
        $scratch = $this->uploadFile((int)$space['id'], 'scratch.txt', 'scratch of the agent', $writer, ['folderNodeId' => $workFolder['id']])['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // a blob of 0.4.0: released, nothing records its scan; the trash keeps it out of the maintenance's pass
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$this->findBlobOfNode((int)$plain['id'])['id']]);
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/trash', null, $writer, 'trash-papers')->getStatusCode());
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $scratch['id'] . '/trash', null, $writer, 'trash-scratch')->getStatusCode());
        $this->assertSame([], static::getDriveMaintenanceService()->scanReleasedBlobsWithoutScanRecord(true), 'in the trash: no live node shows it');

        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/restore', null, $writer, 'restore-papers')->getStatusCode());
        $this->assertTrue($this->findBlobOfNode((int)$plain['id'])['isScanRecorded'], 'restored with its folder where content is scanned: scanned');
        $restoredScratch = static::json($this->callApi('POST', '/api/drive/nodes/' . $scratch['id'] . '/restore', null, $writer, 'restore-scratch'))['driveNode'];
        $this->assertTrue($restoredScratch['isSystem'], 'back in work/');
        $scratchBlob = $this->findBlobOfNode((int)$scratch['id']);
        $this->assertSame('RELEASED', $scratchBlob['state']);
        $this->assertFalse($scratchBlob['isScanRecorded'], 'work/ without the scan: unchanged');
    }

    public function testAVersionRestoredFromTheTrashIsScannedWhenItsBlobHasNoScanRecord(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $first = $this->uploadFile((int)$space['id'], 'plan.txt', 'one', $writer)['driveNode'];
        $second = $this->uploadFile((int)$space['id'], 'plan.txt', 'two-2', $writer, ['expectedLatestVersionId' => $first['latestVersionId']], 'second')['driveNode'];
        $third = $this->uploadFile((int)$space['id'], 'plan.txt', 'three-3', $writer, ['expectedLatestVersionId' => $second['latestVersionId']], 'third')['driveNode'];
        $middleVersionId = (int)$second['latestVersionId'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $middleBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = ?', [$middleVersionId]);
        $trash = $this->callApi('POST', '/api/drive/nodes/' . $third['id'] . '/versions/' . $middleVersionId . '/trash', null, $writer, 'trash-v2');
        $this->assertSame(200, $trash->getStatusCode(), (string)$trash->getContent());
        // a blob of 0.4.0 that only the trashed version shows
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$middleBlobId]);

        $restore = $this->callApi('POST', '/api/drive/nodes/' . $third['id'] . '/versions/' . $middleVersionId . '/trash/restore', null, $writer, 'untrash-v2');
        $this->assertSame(200, $restore->getStatusCode(), (string)$restore->getContent());
        $this->assertNotNull($connection->fetchOne('SELECT "scanLimitBytes" FROM "DriveBlobs" WHERE "id" = ?', [$middleBlobId]), 'scanned on its way back into the history');
    }

    /**
     * The maintenance's pass over released blobs without a scan record (200 per run, oldest first) has its index
     * `(state, scanLimitBytes, id)`, which the pass's condition uses; the pass works the same before the index exists.
     */
    public function testTheUnrecordedBlobPassHasItsIndexAndWorksWithoutIt(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $indexRow = $connection->fetchAssociative(
            'SELECT "indexname", "indexdef" FROM pg_indexes WHERE "tablename" = \'DriveBlobs\' AND "indexdef" LIKE \'%(state, "scanLimitBytes", id)%\''
        );
        $this->assertIsArray($indexRow, 'the index is part of the schema');
        $connection->beginTransaction();
        try {
            // on the near-empty table of the suite the planner would pick any index on `state`, or the primary key
            // for the order by id (a fresh database without statistics): those are left out for this plan (dropped
            // inside the transaction, rolled back)
            foreach (['DriveBlobs_idx_state', 'DriveBlobs_idx_sta_exp'] as $otherIndexName) {
                $connection->executeStatement('DROP INDEX IF EXISTS "' . $otherIndexName . '"');
            }
            $connection->executeStatement('ALTER TABLE "DriveBlobs" DROP CONSTRAINT "DriveBlobs_pkey" CASCADE');
            $connection->executeStatement('SET LOCAL enable_seqscan = off');
            $plan = implode("\n", $connection->fetchFirstColumn(
                'EXPLAIN SELECT "blob"."id" FROM "DriveBlobs" "blob" WHERE "blob"."state" = \'RELEASED\' AND NOT ("blob"."scanLimitBytes" IS NOT NULL) ORDER BY "blob"."id" LIMIT 200'
            ));
        } finally {
            $connection->rollBack();
        }
        $this->assertStringContainsString((string)$indexRow['indexname'], $plan, 'the pass\'s condition is served by the index');
        $this->assertMatchesRegularExpression('/Index Cond: .*"scanLimitBytes" IS NULL/', $plan, 'NOT (… IS NOT NULL) is an index condition, not a filter');

        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'released by 0.4.0', $writer)['driveNode'];
        $plainBlob = $this->findBlobOfNode((int)$plain['id']);
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$plainBlob['id']]);
        $connection->executeStatement('DROP INDEX "' . $indexRow['indexname'] . '"');
        try {
            $runLines = implode("\n", static::getDriveMaintenanceService()->scanReleasedBlobsWithoutScanRecord(false));
            $this->assertStringContainsString(sprintf('put blob %d of space %d back into the scan', $plainBlob['id'], $space['id']), $runLines, 'before the schema apply created the index');
        } finally {
            $connection->executeStatement((string)$indexRow['indexdef']);
        }
    }

    /**
     * A restore locks like a move: its node rows, then the blobs without a scan record in the order of their ids, then
     * the child count and the space row. Another process holds the blob as a move does (the blob first) and, once the
     * restore waits for it, takes the space row as the move's counters and change event do. Had the restore taken the
     * space row before the blob (as up to the knowledge pass of 0.5.1), PostgreSQL would fail one of them with
     * "deadlock detected"; now the restore waits for the move's commit and then scans the blob.
     */
    public function testARestoreAndAMoveOverAnUnscannedBlobNeverDeadlock(): void
    {
        $this->assertRestoreWaitsForAMoveHoldingTheBlob(false);
    }

    /** {@see testARestoreAndAMoveOverAnUnscannedBlobNeverDeadlock()} for a bulk restore (G3): all node rows, then the blobs of all nodes, then the counters */
    public function testABulkRestoreAndAMoveOverAnUnscannedBlobNeverDeadlock(): void
    {
        $this->assertRestoreWaitsForAMoveHoldingTheBlob(true);
    }

    /**
     * The worker's check after a release without the scan never holds its own blob before the others: it locks the
     * blob together with the other blobs without a scan record of the nodes showing it, in the order of their ids. Another
     * process holds the lower blob (as a move over both does) and, once the check waits, takes the check's own blob.
     * Had the check locked its blob first, the two would wait for each other in a circle.
     */
    public function testTheWorkersCheckLocksItsBlobInTheOrderOfTheOthers(): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $first = $this->uploadFile((int)$space['id'], 'plan.txt', 'one', $writer)['driveNode'];
        $second = $this->uploadFile((int)$space['id'], 'plan.txt', 'two-2', $writer, ['expectedLatestVersionId' => $first['latestVersionId']], 'second')['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $lowerBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = ?', [(int)$first['latestVersionId']]);
        $ownBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = ?', [(int)$second['latestVersionId']]);
        $this->assertLessThan($ownBlobId, $lowerBlobId);
        // both blobs of 0.4.0: released, nothing records their scan
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" IN (?, ?)', [$lowerBlobId, $ownBlobId]);

        $lockHolder = $this->startBlobLockHolder($lowerBlobId, 'SELECT "id" FROM "DriveBlobs" WHERE "id" = :rowId FOR UPDATE', $ownBlobId);
        $driveNodesService = static::getDriveNodesService();
        $isRequeued = DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), fn (): bool => $driveNodesService->requeueReleasedUnscannedBlobIfShownWhereContentIsScanned($ownBlobId));
        $lockHolder->wait();
        $this->assertSame(0, $lockHolder->getExitCode(), $lockHolder->getOutput() . $lockHolder->getErrorOutput());
        $this->assertStringContainsString('COMMITTED', $lockHolder->getOutput());
        $this->assertTrue($isRequeued, 'the file shows the blob outside work/: put back into the scan');
        $this->assertNotNull($connection->fetchOne('SELECT "scanLimitBytes" FROM "DriveBlobs" WHERE "id" = ?', [$ownBlobId]), 'scanned (synchronous ingest in the suite)');
    }

    /** A folder with a file on a blob of 0.4.0 in the trash, restored (alone or in a bulk) while another process holds the blob */
    protected function assertRestoreWaitsForAMoveHoldingTheBlob(bool $isBulk): void
    {
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $loose = $this->uploadFile((int)$space['id'], 'loose.txt', 'a file of its own', $writer)['driveNode'];
        $folder = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'papers'], $writer, 'folder-papers'))['driveNode'];
        $plain = $this->uploadFile((int)$space['id'], 'plain.txt', 'released by 0.4.0', $writer, ['folderNodeId' => $folder['id']], 'plain')['driveNode'];
        $plainBlobId = $this->findBlobOfNode((int)$plain['id'])['id'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveBlobs" SET "scanLimitBytes" = NULL WHERE "id" = ?', [$plainBlobId]);
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $loose['id'] . '/trash', null, $writer, 'trash-loose')->getStatusCode());
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/trash', null, $writer, 'trash-papers')->getStatusCode());

        $lockHolder = $this->startBlobLockHolder($plainBlobId, 'UPDATE "DriveSpaces" SET "id" = "id" WHERE "id" = :rowId', (int)$space['id']);
        $restore = $isBulk
            // the file without a blob to scan first: a bulk that finished node by node would hold the space row by then
            ? $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/nodes/restore', ['driveNodeIds' => [$loose['id'], $folder['id']]], $writer, 'bulk-restore')
            : $this->callApi('POST', '/api/drive/nodes/' . $folder['id'] . '/restore', null, $writer, 'restore-papers');
        $lockHolder->wait();
        $this->assertSame(0, $lockHolder->getExitCode(), $lockHolder->getOutput() . $lockHolder->getErrorOutput());
        $this->assertStringContainsString('COMMITTED', $lockHolder->getOutput());
        $this->assertSame(200, $restore->getStatusCode(), (string)$restore->getContent());
        if ($isBulk) {
            $this->assertSame(2, static::json($restore)['result']['processedCount'] ?? null, (string)$restore->getContent());
        }
        $this->assertTrue($this->findBlobOfNode((int)$plain['id'])['isScanRecorded'], 'restored where content is scanned: scanned');
        $spaceRow = $connection->fetchAssociative('SELECT "fileCount", "folderCount" FROM "DriveSpaces" WHERE "id" = ?', [(int)$space['id']]);
        $this->assertSame([$isBulk ? 2 : 1, 1], [(int)$spaceRow['fileCount'], (int)$spaceRow['folderCount']], 'the counters count what came back (the loose file only in the bulk)');
    }

    /**
     * Another process (a plain PDO connection) that locks the blob's row FOR UPDATE in a transaction, waits until a
     * backend of the test database waits for a lock (at most 30 s), then runs `$thenSql` with `:rowId` and commits.
     * Prints `LOCKED` once it holds the blob and `COMMITTED` at the end; exit 1 on a database error (a deadlock).
     */
    protected function startBlobLockHolder(int $lockedBlobId, string $thenSql, int $thenRowId): Process
    {
        $script = <<<'PHP'
            [, $dsn, $user, $password, $lockedBlobId, $thenSql, $thenRowId] = $argv;
            try {
                $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
                $pdo->beginTransaction();
                $pdo->prepare('SELECT "id" FROM "DriveBlobs" WHERE "id" = ? FOR UPDATE')->execute([(int)$lockedBlobId]);
                fwrite(STDOUT, "LOCKED\n");
                $deadline = microtime(true) + 30;
                $isOtherWaiting = false;
                while (!$isOtherWaiting && microtime(true) < $deadline) {
                    $isOtherWaiting = (int)$pdo->query('SELECT count(*) FROM pg_stat_activity WHERE "datname" = current_database() AND "wait_event_type" = \'Lock\' AND "pid" <> pg_backend_pid()')->fetchColumn() > 0;
                    if (!$isOtherWaiting) {
                        usleep(50000);
                    }
                }
                if (!$isOtherWaiting) {
                    fwrite(STDOUT, "NOBODY_WAITED\n");
                }
                $pdo->prepare($thenSql)->execute(['rowId' => (int)$thenRowId]);
                $pdo->commit();
                fwrite(STDOUT, "COMMITTED\n");
            } catch (Throwable $throwable) {
                fwrite(STDOUT, 'FAILED: ' . $throwable->getMessage() . "\n");
                exit(1);
            }
            PHP;
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'], (int)$_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'], $_ENV['PLATFORM_DB_DEFAULT_DATABASE']);
        $lockHolder = new Process(
            [PHP_BINARY, '-r', $script, '--', $dsn, $_ENV['PLATFORM_DB_DEFAULT_USER'], $_ENV['PLATFORM_DB_DEFAULT_PASSWORD'], (string)$lockedBlobId, $thenSql, (string)$thenRowId],
            null,
            null,
            null,
            60
        );
        $lockHolder->start();
        $lockHolder->waitUntil(fn (string $type, string $output): bool => str_contains($lockHolder->getOutput(), 'LOCKED') || str_contains($lockHolder->getOutput(), 'FAILED'));
        $this->assertStringContainsString('LOCKED', $lockHolder->getOutput(), $lockHolder->getErrorOutput());
        return $lockHolder;
    }

    /** `messenger:consume` of the ingest transport for one message, as its own process (a worker) */
    protected function startIngestWorker(): Process
    {
        // the stage `test` with the ingest in a worker (app/config/app/@stages/test-async-ingest)
        $environment = ['APP_STAGE' => ServerTestEnvironment::ASYNC_INGEST_STAGE];
        foreach ($_ENV as $variableName => $value) {
            if (is_string($value)) {
                $environment[$variableName] ??= $value;
            }
        }
        $worker = new Process(
            [PHP_BINARY, '-d', 'memory_limit=1G', dirname(__DIR__, 2) . '/app/bin/console', 'messenger:consume', DriveIngestVersionHandler::TRANSPORT, '--limit=1', '--time-limit=60', '--no-ansi'],
            null,
            $environment,
            null,
            120
        );
        $worker->start();
        return $worker;
    }

    /** True once another backend of the test database waits for a lock; false when the worker ended first or after 60 s */
    protected static function waitForABackendWaitingForALock(Connection $observerConnection, Process $worker): bool
    {
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && $worker->isRunning()) {
            $waitingCount = (int)$observerConnection->fetchOne(
                'SELECT count(*) FROM pg_stat_activity WHERE "datname" = current_database() AND "wait_event_type" = \'Lock\' AND "pid" <> pg_backend_pid()'
            );
            if ($waitingCount > 0) {
                return true;
            }
            usleep(100000);
        }
        return false;
    }

    /** A connection of its own to the test database (another backend than the kernel's) */
    protected static function createDirectConnection(): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'],
            'port' => (int)$_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'],
            'dbname' => $_ENV['PLATFORM_DB_DEFAULT_DATABASE'],
            'user' => $_ENV['PLATFORM_DB_DEFAULT_USER'],
            'password' => $_ENV['PLATFORM_DB_DEFAULT_PASSWORD'],
        ]);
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

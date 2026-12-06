<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * System folders (`systemFolders`: `work` 7 days, `.agent` no expiry): `includeSystem` of the searches C3 and C4 by
 * the rule of the lists, the expiry per folder, the repair of unmarked system folders and a move into one.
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

    public function testMoveIntoASystemFolderMarksTheNodeAndMovingOutKeepsTheMark(): void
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

        $rootNodeId = (int)$space['rootNodeId'];
        $movedOut = static::json($this->callApi('POST', '/api/drive/nodes/' . $inner['id'] . '/move', ['targetFolderNodeId' => $rootNodeId], $writer, 'move-out'))['driveNode'];
        $this->assertTrue($movedOut['isSystem'], 'moved out: still a system node (its content was never scanned as a person\'s file)');

        $renamed = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'agent-notes'], $writer, 'folder-notes'))['driveNode'];
        $renamedToSystem = static::json($this->callApi('POST', '/api/drive/nodes/' . $renamed['id'] . '/move', ['name' => '.agent'], $writer, 'rename-agent'))['driveNode'];
        $this->assertTrue($renamedToSystem['isSystem'], 'a root folder renamed to a system folder name becomes one');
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

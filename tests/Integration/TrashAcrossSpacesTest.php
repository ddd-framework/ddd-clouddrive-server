<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveTrashAcrossSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * C20, the trash over every readable space: the spaces and their counts and rights, the original place of an entry
 * (folder path, a folder that is gone, a version's file), keyset pages without gaps, repeats or an empty last page
 * (also while the trash changes), the space filter, `spaceIds`, a cut beyond `MAX_SPACES`, and a partner who sees only
 * its own spaces.
 */
class TrashAcrossSpacesTest extends ServerApiTestCase
{
    /** @return array<string, mixed> the node */
    protected function uploadInto(int $driveSpaceId, ?int $folderNodeId, string $name, array $claims): array
    {
        $driveNode = $this->uploadFile($driveSpaceId, $name, 'content of ' . $name, $claims, [], 'up-' . $name)['driveNode'];
        if ($folderNodeId !== null) {
            $moved = $this->callApi('POST', '/api/drive/nodes/' . $driveNode['id'] . '/move', ['targetFolderNodeId' => $folderNodeId], $claims, 'move-' . $name);
            $this->assertSame(200, $moved->getStatusCode(), (string)$moved->getContent());
        }
        return $driveNode;
    }

    /** @return array<string, mixed> the folder node */
    protected function createFolder(int $driveSpaceId, string $name, array $claims): array
    {
        $folder = $this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/folders', ['name' => $name], $claims, 'folder-' . $name);
        $this->assertSame(200, $folder->getStatusCode(), (string)$folder->getContent());
        return static::json($folder)['driveNode'];
    }

    protected function restoreNode(int $driveNodeId, array $claims): void
    {
        $restored = $this->callApi('POST', '/api/drive/nodes/' . $driveNodeId . '/restore', null, $claims, 'restore-' . $driveNodeId);
        $this->assertSame(200, $restored->getStatusCode(), (string)$restored->getContent());
    }

    protected function trashNode(int $driveNodeId, array $claims, string $key): void
    {
        $trashed = $this->callApi('POST', '/api/drive/nodes/' . $driveNodeId . '/trash', null, $claims, $key);
        $this->assertSame(200, $trashed->getStatusCode(), (string)$trashed->getContent());
    }

    /** @return array<string, mixed> */
    protected function trashOverview(array $claims, string $query = ''): array
    {
        $response = $this->callApi('GET', '/api/drive/trash' . ($query !== '' ? '?' . $query : ''), null, $claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return static::json($response);
    }

    /** @return array<int, array<string, mixed>> areas by space id */
    protected static function areasById(array $answer): array
    {
        $areas = [];
        foreach (static::elements($answer['areas']) as $area) {
            $areas[(int)$area['driveSpaceId']] = $area;
        }
        return $areas;
    }

    public function testEveryReadableSpaceInOneListWithItsOriginRightsAndPages(): void
    {
        $library = $this->createSpace('library', ['library']);
        $team = $this->createSpace('team', ['team']);
        $world = $this->createSpace('world:9', ['worldFiles:9'], 'default', 'SHARED');
        $manager = static::writerClaims('account:1', ['library']);
        $teamWriter = static::writerClaims('account:2', ['team'], ['READ', 'WRITE']);
        // account:1 manages the library and only reads the team space
        $reader = static::userClaims('account:1', [['scopeKeys' => ['library'], 'rights' => ['MANAGE']], ['scopeKeys' => ['team'], 'rights' => ['READ']]]);
        $partner = static::userClaims('account:9', [['scopeKeys' => ['worldFiles:9'], 'rights' => ['READ', 'WRITE']]], [], 'SHARED');

        $libraryId = (int)$library['id'];
        $reports = $this->createFolder($libraryId, 'Reports', $manager);
        $gone = $this->createFolder($libraryId, 'Gone', $manager);
        $inReports = $this->uploadInto($libraryId, (int)$reports['id'], 'a.txt', $manager);
        $atRoot = $this->uploadInto($libraryId, null, 'b.txt', $manager);
        $inGone = $this->uploadInto($libraryId, (int)$gone['id'], 'd.txt', $manager);
        $this->trashNode((int)$inReports['id'], $manager, 'trash-a');
        $this->trashNode((int)$atRoot['id'], $manager, 'trash-b');
        $this->trashNode((int)$inGone['id'], $manager, 'trash-d');
        // the folder follows its file into the trash: d.txt stays an entry of its own whose folder is gone
        $this->trashNode((int)$gone['id'], $manager, 'trash-gone');
        $firstVersion = $this->uploadFile($libraryId, 'plan.txt', 'one', $manager, [], 'plan-1')['driveNode'];
        $secondVersion = $this->uploadFile($libraryId, 'plan.txt', 'two-2', $manager, ['expectedLatestVersionId' => $firstVersion['latestVersionId']], 'plan-2')['driveNode'];
        $this->uploadFile($libraryId, 'plan.txt', 'three-3', $manager, ['expectedLatestVersionId' => $secondVersion['latestVersionId']], 'plan-3');
        $trashedVersion = $this->callApi('POST', '/api/drive/nodes/' . $firstVersion['id'] . '/versions/' . $secondVersion['latestVersionId'] . '/trash', null, $manager, 'trash-plan-2');
        $this->assertSame(200, $trashedVersion->getStatusCode(), (string)$trashedVersion->getContent());
        $teamFile = $this->uploadInto((int)$team['id'], null, 't.txt', $teamWriter);
        $this->trashNode((int)$teamFile['id'], $teamWriter, 'trash-t');
        $worldFile = $this->uploadInto((int)$world['id'], null, 'p.txt', $partner);
        $this->trashNode((int)$worldFile['id'], $partner, 'trash-p');

        // pages of four, no gap, no repeat; the areas count the whole trash
        $keys = [];
        $entriesByName = [];
        $cursor = null;
        $pageCount = 0;
        do {
            $page = $this->trashOverview($reader, 'limit=4' . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : ''));
            foreach (static::elements($page['entries']) as $entry) {
                $keys[] = $entry['kind'] . '-' . $entry['id'];
                $entriesByName[$entry['kind'] === 'VERSION' ? 'version:' . $entry['name'] : $entry['name']] = $entry;
            }
            $cursor = $page['nextCursor'] ?? null;
            $pageCount++;
        } while ($cursor !== null && $pageCount < 10);
        $this->assertSame(2, $pageCount, '6 entries in pages of 4');
        $this->assertCount(6, $keys);
        $this->assertSame($keys, array_values(array_unique($keys)), 'no entry twice');
        $areas = static::areasById($page);
        $this->assertSame([$libraryId, (int)$team['id']], array_keys($areas), 'the partner space is not readable');
        $this->assertSame(5, (int)$areas[$libraryId]['entryCount']);
        $this->assertSame(1, (int)$areas[(int)$team['id']]['entryCount']);
        $this->assertTrue($areas[$libraryId]['canEmpty']);
        $this->assertFalse($areas[(int)$team['id']]['canRestore'], 'read only: no restore');
        $this->assertFalse($areas[(int)$team['id']]['canEmpty']);

        $this->assertSame('Reports', $entriesByName['a.txt']['originPath']);
        $this->assertFalse($entriesByName['a.txt']['isOriginFolderGone']);
        $this->assertSame('', $entriesByName['b.txt']['originPath']);
        $this->assertTrue($entriesByName['d.txt']['isOriginFolderGone'], 'its folder is in the trash: a restore goes to the root');
        $this->assertSame('FOLDER', $entriesByName['Gone']['nodeType']);
        $this->assertSame('account:1', $entriesByName['a.txt']['trashedByPrincipalKey']);
        $this->assertNotEmpty($entriesByName['a.txt']['purgeAfter']);
        $version = $entriesByName['version:plan.txt'];
        $this->assertSame((int)$firstVersion['id'], (int)$version['driveNodeId']);
        $this->assertSame(2, (int)$version['versionNumber']);
        $this->assertSame('plan.txt', $version['originPath']);
        $this->assertTrue($version['canPurge']);
        $this->assertFalse($entriesByName['t.txt']['canPurge']);

        // exactly a page: no next cursor, no empty last page
        $exactPage = $this->trashOverview($reader, 'limit=6');
        $this->assertCount(6, static::elements($exactPage['entries']));
        $this->assertNull($exactPage['nextCursor'] ?? null);
        // keyset pages stay stable while the trash changes: a newer entry trashed between the pages is not on page two
        $firstPage = $this->trashOverview($reader, 'limit=4');
        $firstKeys = array_map(static fn(array $entry): string => $entry['kind'] . '-' . $entry['id'], static::elements($firstPage['entries']));
        $lateFile = $this->uploadInto($libraryId, null, 'late.txt', $manager);
        $this->trashNode((int)$lateFile['id'], $manager, 'trash-late');
        $secondPage = $this->trashOverview($reader, 'limit=4&cursor=' . rawurlencode($firstPage['nextCursor']));
        $secondKeys = array_map(static fn(array $entry): string => $entry['kind'] . '-' . $entry['id'], static::elements($secondPage['entries']));
        $this->assertCount(2, $secondKeys);
        $this->assertSame([], array_intersect($firstKeys, $secondKeys), 'no entry twice');
        $this->assertNull($secondPage['nextCursor'] ?? null);
        $this->assertSame(400, $this->callApi('GET', '/api/drive/trash?cursor=o:4', null, $reader)->getStatusCode(), 'no offset cursor');
        $this->restoreNode((int)$lateFile['id'], $manager);

        // the space filter narrows the entries, the areas stay
        $teamOnly = $this->trashOverview($reader, 'driveSpaceId=' . $team['id']);
        $this->assertSame(['t.txt'], array_map(static fn(array $entry): string => $entry['name'], static::elements($teamOnly['entries'])));
        $this->assertCount(2, static::elements($teamOnly['areas']));
        // spaceIds: only those spaces are asked about
        $libraryOnly = $this->trashOverview($reader, 'spaceIds=' . $libraryId);
        $this->assertSame([$libraryId], array_keys(static::areasById($libraryOnly)));
        $this->assertCount(5, static::elements($libraryOnly['entries']));
        $this->assertSame(400, $this->callApi('GET', '/api/drive/trash?spaceIds=x', null, $reader)->getStatusCode());

        // a partner: only its spaces, also when it names others
        $partnerAnswer = $this->trashOverview($partner, 'spaceIds=' . $libraryId . ',' . $world['id']);
        $this->assertSame([(int)$world['id']], array_keys(static::areasById($partnerAnswer)));
        $this->assertSame(['p.txt'], array_map(static fn(array $entry): string => $entry['name'], static::elements($partnerAnswer['entries'])));
        $this->assertFalse(static::areasById($partnerAnswer)[(int)$world['id']]['canEmpty'], 'a partner never empties');
    }

    public function testMoreSpacesThanOneAnswerCoversAreCut(): void
    {
        $first = $this->createSpace('first', ['first']);
        $second = $this->createSpace('second', ['second']);
        $driveTrashAcrossSpacesService = new class () extends DriveTrashAcrossSpacesService {
            public const int MAX_SPACES = 1;
        };
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveTrashCoveredSpaces = $driveTrashAcrossSpacesService->findCoveredSpaces([(int)$second['id'], (int)$first['id']]);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->assertTrue($driveTrashCoveredSpaces->isCut);
        $this->assertSame([(int)$first['id']], array_map(static fn(DriveSpace $driveSpace): int => (int)$driveSpace->id, $driveTrashCoveredSpaces->driveSpaces->getElements()), 'the first by id');
    }

    public function testTheSettingsAnnounceTheRoute(): void
    {
        $settings = static::json($this->callApi('GET', '/api/drive/settings', null, static::systemClaims()));
        $this->assertTrue($settings['trashAcrossSpacesEnabled']);
    }
}

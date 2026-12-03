<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * An older version in the trash on its own (D6, D7, C5b, G4b): rights, the current and the newest version stay, the
 * history and the trash list, restore into the history, purge, emptying the trash, the trash retention, the quota and
 * the activity; a pending version (newer than the shown one) is never trashed, a trashed one never released as the
 * shown one, a purge leaves a version restored meanwhile, the list has no empty last page.
 */
class VersionTrashTest extends ServerApiTestCase
{
    /** A space with a file of three versions (newest first) and its writer's claims */
    protected function createFileWithThreeVersions(): VersionTrashFileFixture
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library']);
        $first = $this->uploadFile((int)$space['id'], 'plan.txt', 'one', $claims)['driveNode'];
        $second = $this->uploadFile((int)$space['id'], 'plan.txt', 'two-2', $claims, ['expectedLatestVersionId' => $first['latestVersionId']], 'second')['driveNode'];
        $third = $this->uploadFile((int)$space['id'], 'plan.txt', 'three-3', $claims, ['expectedLatestVersionId' => $second['latestVersionId']], 'third')['driveNode'];
        $versions = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $third['id'] . '/versions', null, $claims))['items']);
        $this->assertCount(3, $versions);
        return new VersionTrashFileFixture($space, $claims, $third, $versions);
    }

    public function testAnOlderVersionGoesToTheTrashAndBackIntoTheHistory(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $space = $versionTrashFileFixture->space;
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        [$current, $middle, $oldest] = $versions;
        $this->assertFalse($current['isTrashable']);
        $this->assertSame(DriveFileVersionListItem::TRASH_REFUSAL_IS_CURRENT, $current['trashRefusalCode']);
        $this->assertTrue($middle['isTrashable']);

        $trashed = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/trash', null, $claims, 'trash-v2');
        $this->assertSame(200, $trashed->getStatusCode(), (string)$trashed->getContent());
        $history = static::elements(static::json($trashed)['items']);
        $this->assertSame([3, 1], array_map(static fn(array $version): int => (int)$version['versionNumber'], $history), 'the trashed version left the history');

        $trashList = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/trash/versions', null, $claims));
        $entries = static::elements($trashList['items']);
        $this->assertCount(1, $entries);
        $this->assertSame((int)$middle['id'], (int)$entries[0]['id']);
        $this->assertSame('plan.txt', $entries[0]['filePath']);
        $this->assertSame('account:1', $entries[0]['trashedByPrincipalKey']);
        $this->assertNotEmpty($entries[0]['purgeAfter']);

        $this->assertSame(404, $this->callApi('GET', '/api/drive/nodes/' . $file['id'] . '/content?purpose=DOWNLOAD&versionId=' . $middle['id'], null, $claims)->getStatusCode(), 'a trashed version has no content');
        $restoreAsCurrent = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/restore', null, $claims, 'restore-trashed-as-current');
        $this->assertSame(400, $restoreAsCurrent->getStatusCode());

        $back = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/trash/restore', null, $claims, 'untrash-v2');
        $this->assertSame(200, $back->getStatusCode(), (string)$back->getContent());
        $history = static::elements(static::json($back)['items']);
        $this->assertSame([3, 2, 1], array_map(static fn(array $version): int => (int)$version['versionNumber'], $history));
        $this->assertTrue($history[0]['isCurrent'], 'the restored version is not the current one');
        $this->assertSame('three-3', $this->callApi('GET', '/api/drive/nodes/' . $file['id'] . '/bytes', null, $claims)->getContent());

        $events = EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT "eventType" FROM "DriveChangeEvents" WHERE "driveFileVersionId" = ? ORDER BY "id"',
            [(int)$middle['id']]
        );
        $this->assertContains('VERSION_TRASHED', $events);
        $this->assertContains('VERSION_RESTORED', $events);
    }

    public function testTheCurrentAndTheNewestVersionAreNeverTrashed(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        $refused = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[0]['id'] . '/trash', null, $claims, 'trash-current');
        $this->assertSame(400, $refused->getStatusCode());
        $this->assertSame(DriveFileVersionListItem::TRASH_REFUSAL_IS_CURRENT, static::json($refused)['reasonCode'] ?? null);
    }

    public function testAVersionNewerThanTheShownOneIsPendingAndNeverTrashed(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        [, $middle, $oldest] = $versions;
        // the file shows its oldest version: the middle one is newer, still to be released (as during a scan)
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "currentVersionId" = ? WHERE "id" = ?', [(int)$oldest['id'], (int)$file['id']]);
        $history = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $file['id'] . '/versions', null, $claims))['items']);
        $this->assertSame(DriveFileVersionListItem::TRASH_REFUSAL_IS_PENDING, $history[1]['trashRefusalCode']);
        $refused = $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/trash', null, $claims, 'trash-pending');
        $this->assertSame(400, $refused->getStatusCode());
        $this->assertSame(DriveFileVersionListItem::TRASH_REFUSAL_IS_PENDING, static::json($refused)['reasonCode'] ?? null);
    }

    public function testATrashedVersionNeverBecomesTheShownOneOnRelease(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        [, $middle, $oldest] = $versions;
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // the file shows its oldest version; the middle one went to the trash before its (re)scan released it
        $connection->executeStatement('UPDATE "DriveNodes" SET "currentVersionId" = ? WHERE "id" = ?', [(int)$oldest['id'], (int)$file['id']]);
        $connection->executeStatement('UPDATE "DriveFileVersions" SET "trashedAt" = NOW() WHERE "id" = ?', [(int)$middle['id']]);
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $middleVersion = $driveVersionsService->find((int)$middle['id'], false);
            $driveVersionsService->releaseVersion($middleVersion, $driveBlobsService->find((int)$middleVersion->driveBlobId, false));
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->assertSame((int)$oldest['id'], (int)$connection->fetchOne('SELECT "currentVersionId" FROM "DriveNodes" WHERE "id" = ?', [(int)$file['id']]), 'the shown version stays');

        // not in the trash: the same release moves the read head
        $connection->executeStatement('UPDATE "DriveFileVersions" SET "trashedAt" = NULL WHERE "id" = ?', [(int)$middle['id']]);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $middleVersion = $driveVersionsService->find((int)$middle['id'], false);
            $driveVersionsService->releaseVersion($middleVersion, $driveBlobsService->find((int)$middleVersion->driveBlobId, false));
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->assertSame((int)$middle['id'], (int)$connection->fetchOne('SELECT "currentVersionId" FROM "DriveNodes" WHERE "id" = ?', [(int)$file['id']]));
    }

    public function testAPurgeLeavesAVersionRestoredMeanwhile(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        $middle = $versions[1];
        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/trash', null, $claims, 'trash-v2');
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            // read as trashed (a purge about to run) ...
            $staleVersion = $driveVersionsService->find((int)$middle['id'], false);
            $this->assertTrue($staleVersion->isTrashed());
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        // ... restored before the purge's delete
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $middle['id'] . '/trash/restore', null, $claims, 'untrash-v2')->getStatusCode());
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $this->assertFalse($driveMaintenanceService->purgeTrashedVersion($staleVersion));
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveFileVersions" WHERE "id" = ?', [(int)$middle['id']]), 'the restored version stays');
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "driveFileVersionId" = ? AND "eventType" = ?', [(int)$middle['id'], 'VERSION_PURGED']));
    }

    public function testTheVersionTrashListHasNoEmptyLastPage(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $space = $versionTrashFileFixture->space;
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[1]['id'] . '/trash', null, $claims, 'trash-v2');
        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[2]['id'] . '/trash', null, $claims, 'trash-v1');
        $exactPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/trash/versions?limit=2', null, $claims));
        $this->assertCount(2, static::elements($exactPage['items']));
        $this->assertNull($exactPage['nextCursor'] ?? null, 'exactly a page: no next page');
        $firstPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/trash/versions?limit=1', null, $claims));
        $this->assertNotNull($firstPage['nextCursor'] ?? null);
        $lastPage = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/trash/versions?limit=1&cursor=' . rawurlencode($firstPage['nextCursor']), null, $claims));
        $this->assertCount(1, static::elements($lastPage['items']));
        $this->assertNull($lastPage['nextCursor'] ?? null);
    }

    public function testRights(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $space = $versionTrashFileFixture->space;
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        $reader = static::writerClaims('account:2', ['library'], ['READ']);
        $readerHistory = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $file['id'] . '/versions', null, $reader))['items']);
        $this->assertFalse($readerHistory[1]['isTrashable']);
        $this->assertSame(DriveFileVersionListItem::TRASH_REFUSAL_NO_RIGHT, $readerHistory[1]['trashRefusalCode']);
        $this->assertSame(403, $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[1]['id'] . '/trash', null, $reader, 'reader-trash')->getStatusCode());

        $writer = static::writerClaims('account:3', ['library'], ['READ', 'WRITE']);
        $this->assertSame(200, $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[1]['id'] . '/trash', null, $writer, 'writer-trash')->getStatusCode(), 'write right trashes a version, like a file');
        $purgeByWriter = $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/versions/purge', ['driveFileVersionIds' => [(int)$versions[1]['id']]], $writer, 'writer-purge');
        $this->assertSame(403, $purgeByWriter->getStatusCode(), 'for good only with the manage right, like files');
        $this->assertSame(200, $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/versions/purge', ['driveFileVersionIds' => [(int)$versions[1]['id']]], $claims, 'manager-purge')->getStatusCode());

        $partnerSpace = $this->createSpace('world:9', ['worldFiles:9'], 'default', 'SHARED');
        $partner = static::userClaims('account:9', [['scopeKeys' => ['worldFiles:9'], 'rights' => ['READ', 'WRITE']]], [], 'SHARED');
        $partnerFirst = $this->uploadFile((int)$partnerSpace['id'], 'offer.txt', 'a', $partner, [], 'p1')['driveNode'];
        $this->uploadFile((int)$partnerSpace['id'], 'offer.txt', 'bb', $partner, ['expectedLatestVersionId' => $partnerFirst['latestVersionId']], 'p2');
        $partnerTrash = $this->callApi('POST', '/api/drive/nodes/' . $partnerFirst['id'] . '/versions/' . $partnerFirst['latestVersionId'] . '/trash', null, $partner, 'partner-trash');
        $this->assertSame(200, $partnerTrash->getStatusCode(), (string)$partnerTrash->getContent());
    }

    public function testPurgeEmptyRetentionAndQuota(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $space = $versionTrashFileFixture->space;
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $this->assertSpaceUsage($driveBlobsService, (int)$space['id'], 8, 0);

        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[1]['id'] . '/trash', null, $claims, 'trash-v2');
        $this->assertSpaceUsage($driveBlobsService, (int)$space['id'], 3, 5, 'a trashed version still counts, as trash');

        $purge = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/versions/purge', ['driveFileVersionIds' => [(int)$versions[1]['id'], 999999]], $claims, 'purge-v2'));
        $this->assertSame(1, (int)$purge['result']['versionCount']);
        $this->assertCount(1, static::elements($purge['result']['skipped']));
        $this->assertSpaceUsage($driveBlobsService, (int)$space['id'], 3, 0, 'purged: the bytes are free at once');

        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[2]['id'] . '/trash', null, $claims, 'trash-v1');
        $emptied = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/trash/empty', null, $claims, 'empty'));
        $this->assertSame(1, (int)$emptied['result']['versionCount'], 'emptying the trash takes the trashed versions');
        $history = static::elements(static::json($this->callApi('GET', '/api/drive/nodes/' . $file['id'] . '/versions', null, $claims))['items']);
        $this->assertCount(1, $history);
    }

    public function testTheTrashRetentionPurgesATrashedVersion(): void
    {
        $versionTrashFileFixture = $this->createFileWithThreeVersions();
        $claims = $versionTrashFileFixture->claims;
        $file = $versionTrashFileFixture->file;
        $versions = $versionTrashFileFixture->versions;
        $this->callApi('POST', '/api/drive/nodes/' . $file['id'] . '/versions/' . $versions[1]['id'] . '/trash', null, $claims, 'trash-v2');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "DriveFileVersions" SET "trashedAt" = NOW() - INTERVAL \'400 days\' WHERE "id" = ?', [(int)$versions[1]['id']]);
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $lines = $driveMaintenanceService->purgeExpiredTrash(false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->assertContains(sprintf('purged trashed version %d of node %d of space %d', (int)$versions[1]['id'], (int)$file['id'], (int)$file['driveSpaceId']), $lines);
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveFileVersions" WHERE "id" = ?', [(int)$versions[1]['id']]));
        $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveChangeEvents" WHERE "driveFileVersionId" = ? AND "eventType" = ?', [(int)$versions[1]['id'], 'VERSION_PURGED']));
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $this->assertNotNull($driveVersionsService);
    }

    /** The space's older-version and trash bytes are as expected */
    protected function assertSpaceUsage(DriveBlobsService $driveBlobsService, int $driveSpaceId, int $expectedOlderVersionBytes, int $expectedTrashedBytes, string $message = ''): void
    {
        $driveSpaceUsage = $driveBlobsService->findSpaceUsages([$driveSpaceId])->getElements()[0];
        $this->assertSame($expectedOlderVersionBytes, $driveSpaceUsage->olderVersionBytes, $message);
        $this->assertSame($expectedTrashedBytes, $driveSpaceUsage->trashedBytes, $message);
    }
}

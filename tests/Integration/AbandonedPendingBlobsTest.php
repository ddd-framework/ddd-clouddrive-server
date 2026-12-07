<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Doctrine\DBAL\DriverManager;

/**
 * The maintenance sweeps abandoned PENDING blobs: a completed upload (or a server copy) whose file was never written,
 * untouched for `unfinishedUploadExpiryHours`, used by no version and no working-copy entry. Object first, row last;
 * a row a write holds is skipped; a write after the sweep finds no blob.
 */
class AbandonedPendingBlobsTest extends ServerApiTestCase
{
    public function testAnAbandonedPendingBlobIsSweptWithItsObjectAndRowAndADryRunRemovesNothing(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $driveBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'old');
        $usedBytesBefore = $this->findUsedBytes((int)$space['id']);
        $this->ageBlob($driveBlobId, 25);
        $storageKey = $this->findStorageKey($driveBlobId);
        $objectStorage = static::getBlobsService()->getObjectStorage();
        $this->assertTrue($objectStorage->objectExists($storageKey));

        $dryRunLines = static::getMaintenanceService()->sweepAbandonedPendingBlobs(true);
        $this->assertSame([
            sprintf('would sweep abandoned pending blob %d (8 bytes) of space %d', $driveBlobId, (int)$space['id']),
            'would sweep 1 abandoned pending blobs (8 bytes)',
        ], $dryRunLines);
        $this->assertTrue($objectStorage->objectExists($storageKey), 'a dry run deletes no object');
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($driveBlobId), 'a dry run deletes no row');

        $sweptLines = static::getMaintenanceService()->sweepAbandonedPendingBlobs(false);
        $this->assertSame([
            sprintf('swept abandoned pending blob %d (8 bytes) of space %d', $driveBlobId, (int)$space['id']),
            'swept 1 abandoned pending blobs (8 bytes)',
        ], $sweptLines);
        $this->assertFalse($objectStorage->objectExists($storageKey), 'the object is deleted');
        $this->assertNull($this->findState($driveBlobId), 'the row is deleted');
        $this->assertSame($usedBytesBefore - 8, $this->findUsedBytes((int)$space['id']), 'the reserved bytes go back to the quota');
        $this->assertSame([], static::getMaintenanceService()->sweepAbandonedPendingBlobs(false), 'the next run finds nothing');
    }

    public function testTheMaintenanceRunSweepsThemAndAYoungOneStays(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $oldBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'old');
        $youngBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'young');
        $this->ageBlob($oldBlobId, 25);
        // younger than unfinishedUploadExpiryHours (24): the client may still send F5 with it
        $this->ageBlob($youngBlobId, 23);

        $resultLines = static::getMaintenanceService()->runMaintenance(false);
        $this->assertContains(sprintf('swept abandoned pending blob %d (8 bytes) of space %d', $oldBlobId, (int)$space['id']), $resultLines);
        $this->assertNull($this->findState($oldBlobId));
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($youngBlobId), 'a young one stays');
        $this->assertTrue(static::getBlobsService()->getObjectStorage()->objectExists($this->findStorageKey($youngBlobId)));
    }

    public function testAPendingBlobAVersionOrAWorkingCopyEntryUsesStays(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        // a version (and its node) on a blob still waiting for its scan
        $node = $this->uploadFile((int)$space['id'], 'kept.txt', 'kept bytes', $claims)['driveNode'];
        $versionBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ?', [(int)$node['id']]);
        $this->setState($versionBlobId, DriveBlob::STATE_PENDING);
        $this->ageBlob($versionBlobId, 48);
        // a working-copy entry's staged blob
        $agentSpace = $this->createSpace('agentSpace:3', ['agentDrive:account:3']);
        $agentClaims = static::writerClaims('account:3', ['agentDrive:account:3'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $agentSpace['id'] . '/workingCopies/sandbox-1', null, $agentClaims, 'wc-1'))['driveWorkingCopy'];
        $content = "print('hi')\n";
        $staged = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 'src/main.py', 'changeKind' => 'ADDED', 'sizeBytes' => strlen($content), 'sha256' => hash('sha256', $content), 'contentType' => 'text/x-python']]], $agentClaims, 'stage-1');
        $this->assertSame(200, $staged->getStatusCode(), (string)$staged->getContent());
        $stagedBlobId = (int)static::elements(static::json($staged)['stagedUploads'])[0]['stagedBlob']['driveBlobId'];
        $this->setState($stagedBlobId, DriveBlob::STATE_PENDING);
        $this->ageBlob($stagedBlobId, 48);

        $this->assertSame([], static::getMaintenanceService()->sweepAbandonedPendingBlobs(false));
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($versionBlobId), 'a version uses it');
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($stagedBlobId), 'a working-copy entry uses it');
        // also when the purge is called for them directly: the check under the lock refuses
        $this->assertFalse(static::getBlobsService()->purgeBlob(static::getBlobsService()->find($versionBlobId, false), true));
        $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($versionBlobId));
    }

    public function testARowAWriteHoldsIsSkippedAndSweptOnTheNextRun(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $driveBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'held');
        $this->ageBlob($driveBlobId, 25);
        // another process writes a version on the blob right now: it holds the row FOR SHARE until its commit
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $writerConnection = DriverManager::getConnection($connection->getParams());
        $writerConnection->beginTransaction();
        try {
            $this->assertSame(DriveBlob::STATE_PENDING, $writerConnection->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ? FOR SHARE', [$driveBlobId]));
            $this->assertSame([], static::getMaintenanceService()->sweepAbandonedPendingBlobs(false), 'skipped, never waited for');
            $this->assertSame(DriveBlob::STATE_PENDING, $this->findState($driveBlobId));
        } finally {
            $writerConnection->rollBack();
            $writerConnection->close();
        }
        $this->assertCount(2, static::getMaintenanceService()->sweepAbandonedPendingBlobs(false), 'the writer gave up: the next run sweeps it');
        $this->assertNull($this->findState($driveBlobId));
    }

    public function testAFinishingUploadAndTheSweepNeverBothWin(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        // the upload finishes first: its version keeps the blob
        $finishedBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'finished');
        $this->ageBlob($finishedBlobId, 25);
        $finished = $this->callApi('POST', '/api/drive/uploads/' . $finishedBlobId . '/complete', ['name' => 'finished-late.txt'], $claims, 'finished-late');
        $this->assertSame(200, $finished->getStatusCode(), (string)$finished->getContent());
        $this->assertFalse(static::json($finished)['isConflict'] ?? false);
        $this->assertSame([], static::getMaintenanceService()->sweepAbandonedPendingBlobs(false));
        $this->assertNotNull($this->findState($finishedBlobId), 'the written file keeps its blob');
        $this->assertSame('finished', $this->callApi('GET', '/api/drive/nodes/' . static::json($finished)['driveNode']['id'] . '/bytes', null, $claims)->getContent());

        // the sweep wins first: the late upload fails cleanly and writes nothing
        $sweptBlobId = $this->createAbandonedPendingBlob((int)$space['id'], $claims, 'swept');
        $this->ageBlob($sweptBlobId, 25);
        $this->assertCount(2, static::getMaintenanceService()->sweepAbandonedPendingBlobs(false));
        $late = $this->callApi('POST', '/api/drive/uploads/' . $sweptBlobId . '/complete', ['name' => 'swept-late.txt'], $claims, 'swept-late');
        $this->assertContains($late->getStatusCode(), [404, 409], (string)$late->getContent());
        $this->assertSame(0, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT COUNT(*) FROM "DriveNodes" WHERE "name" = ?', ['swept-late.txt']), 'no file without content');
    }

    /**
     * A completed upload whose file was never written: the name is taken and F5 names no version to replace, so the
     * write answers a conflict and the blob stays PENDING without a version (8 bytes: "<prefix>" padded)
     *
     * @param array<string, mixed> $claims
     */
    protected function createAbandonedPendingBlob(int $driveSpaceId, array $claims, string $keyPrefix): int
    {
        $name = 'taken-' . $keyPrefix . '.txt';
        $this->uploadFile($driveSpaceId, $name, 'first', $claims, [], $keyPrefix . '-first');
        $conflict = $this->uploadFile($driveSpaceId, $name, str_pad($keyPrefix, 8, '.'), $claims, [], $keyPrefix . '-second');
        $this->assertTrue($conflict['isConflict'] ?? false, 'the second write is a conflict');
        $driveBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "blob"."id" FROM "DriveBlobs" "blob" WHERE "blob"."state" = ? AND "blob"."driveSpaceId" = ?
               AND NOT EXISTS (SELECT 1 FROM "DriveFileVersions" "version" WHERE "version"."driveBlobId" = "blob"."id")
             ORDER BY "blob"."id" DESC LIMIT 1',
            [DriveBlob::STATE_PENDING, $driveSpaceId]
        );
        $this->assertGreaterThan(0, $driveBlobId);
        return $driveBlobId;
    }

    /** The blob's last activity `$hours` back (created, updated, the ingest marks) */
    protected function ageBlob(int $driveBlobId, int $hours): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveBlobs" SET "created" = "created" - make_interval(hours => ?), "updated" = "updated" - make_interval(hours => ?),
                "ingestDispatchedAt" = "ingestDispatchedAt" - make_interval(hours => ?), "ingestHandledAt" = "ingestHandledAt" - make_interval(hours => ?)
             WHERE "id" = ?',
            [$hours, $hours, $hours, $hours, $driveBlobId]
        );
    }

    protected function setState(int $driveBlobId, string $state): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveBlobs" SET "state" = ? WHERE "id" = ?', [$state, $driveBlobId]);
    }

    protected function findState(int $driveBlobId): ?string
    {
        $state = EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
        return $state !== false ? (string)$state : null;
    }

    protected function findStorageKey(int $driveBlobId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "storageKey" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]);
    }

    protected function findUsedBytes(int $driveSpaceId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "usedBytes" FROM "DriveSpaces" WHERE "id" = ?', [$driveSpaceId]);
    }

    protected static function getBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected static function getMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}

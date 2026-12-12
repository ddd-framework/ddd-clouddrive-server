<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveObjectImportReport;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveStoredObjectDigest;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\ObjectStorageService;
use DDD\Infrastructure\Services\Service;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Copies the objects of the drive's blobs from another store (the old bucket of a host that ran the embedded drive,
 * or any store holding the same keys) into the drive's store: `app:drive:import-objects --sourceStore=<name>`
 * (docs/operations.md › Import of a 0.9 drive). The source is a named store of Core's object storage, configured only
 * by its environment (`PLATFORM_STORAGE_<NAME>_*`, read-only keys suffice). Two stores of different providers or
 * projects work alike: every object is streamed through this process (a temporary file), never copied on the server.
 *
 * For every blob row, by id: an object the target already holds with the blob's size counts as present (with
 * `$isExistingVerified` also its sha256); otherwise the source object is read to a temporary file, its size and sha256
 * are compared with the row, and only an equal object is written (never over an existing one). A blob whose state
 * says it has an object (RELEASED, PENDING, STAGED, SCAN_FAILED) and that the source lacks is reported missing; other
 * states are copied when the source holds them (BLOCKED, FAILED) or skipped (UPLOADING, PURGING). The derived
 * objects of a blob (PDF rendition, its failure marker, the sanitised SVG copy) are looked up in the source first and
 * copied when the source holds them and the target does not; they are counted apart from the blob objects.
 * Idempotent: a second run finds everything present. One failing blob or derived object never stops the others.
 *
 * A dry run reads no object: HEAD on target and source (a derived object: source first), existence and size against the blob; the sha256 is compared at
 * the real run. With an output a progress line comes every PROGRESS_EVERY_BLOBS blobs and every PROGRESS_EVERY_SECONDS
 * seconds. Shards (`$shardIndex` of `$shardCount`, by blob id modulo) let several processes copy side by side, each its
 * own part; every shard is a complete run of its blobs (idempotent, own report).
 */
class DriveObjectImportService extends Service
{
    public const int BATCH_SIZE = 500;

    public const int PROGRESS_EVERY_BLOBS = 100;

    public const int PROGRESS_EVERY_SECONDS = 30;

    /** @var string[] states without an object to copy */
    public const array STATES_WITHOUT_OBJECT = [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_PURGING];

    public function copyBlobObjectsFromStore(
        string $sourceStoreName,
        bool $isDryRun,
        bool $isExistingVerified = false,
        int $maxBlobs = 100000,
        ?OutputInterface $progressOutput = null,
        int $shardIndex = 0,
        int $shardCount = 1
    ): DriveObjectImportReport {
        if ($shardCount < 1 || $shardIndex < 0 || $shardIndex >= $shardCount) {
            throw new InternalErrorException(sprintf('Shard %d of %d: the index is 0 to count - 1.', $shardIndex, $shardCount));
        }
        $driveObjectImportReport = new DriveObjectImportReport();
        $driveObjectImportReport->isDryRun = $isDryRun;
        $sourceObjectStorage = $this->getSourceObjectStorage($sourceStoreName);
        $targetObjectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $blobTableName = DBDriveBlobModel::getTableName();
        $shardCondition = sprintf('MOD("id", %d) = %d', $shardCount, $shardIndex);
        $driveObjectImportReport->totalBlobs = min($maxBlobs, (int)$connection->fetchOne('SELECT COUNT(*) FROM "' . $blobTableName . '" WHERE ' . $shardCondition));
        $startedAt = microtime(true);
        $lastProgressAt = $startedAt;
        $afterDriveBlobId = 0;
        while ($driveObjectImportReport->checkedBlobs < $maxBlobs) {
            $blobRows = $connection->fetchAllAssociative(
                'SELECT "id", "storageKey", "state", "sizeBytes", "sha256", "contentType" FROM "' . $blobTableName . '" WHERE "id" > ? AND ' . $shardCondition . ' ORDER BY "id" LIMIT ' . static::BATCH_SIZE,
                [$afterDriveBlobId]
            );
            if ($blobRows === []) {
                break;
            }
            foreach ($blobRows as $blobRow) {
                $afterDriveBlobId = (int)$blobRow['id'];
                $driveObjectImportReport->checkedBlobs++;
                $this->copyObjectsOfBlob($blobRow, $sourceObjectStorage, $targetObjectStorage, $isDryRun, $isExistingVerified, $driveObjectImportReport);
                $now = microtime(true);
                if ($progressOutput !== null
                    && ($driveObjectImportReport->checkedBlobs % static::PROGRESS_EVERY_BLOBS === 0 || $now - $lastProgressAt >= static::PROGRESS_EVERY_SECONDS)) {
                    $progressOutput->writeln($driveObjectImportReport->buildProgressLine($now - $startedAt));
                    $lastProgressAt = $now;
                }
                if ($driveObjectImportReport->checkedBlobs >= $maxBlobs) {
                    break;
                }
            }
        }
        $driveObjectImportReport->lines[] = $driveObjectImportReport->buildSummaryLine();
        return $driveObjectImportReport;
    }

    /**
     * Size and sha256 of a stored object, streamed (chunks of a streaming store, else a temporary file); null when the
     * object does not exist.
     */
    public function buildStoredObjectDigest(ObjectStorage $objectStorage, string $storageKey): ?DriveStoredObjectDigest
    {
        if ($objectStorage instanceof StreamingObjectStorage) {
            $chunks = $objectStorage->readObjectChunks($storageKey);
            if ($chunks === null) {
                return null;
            }
            $hashContext = hash_init('sha256');
            $sizeBytes = 0;
            foreach ($chunks as $chunk) {
                hash_update($hashContext, $chunk);
                $sizeBytes += strlen($chunk);
            }
            return DriveStoredObjectDigest::create($sizeBytes, hash_final($hashContext));
        }
        DriveBlobsService::throwUnlessWholeObjectCopyAllowed($objectStorage);
        $temporaryFilePath = $this->createTemporaryFilePath();
        try {
            if (!$objectStorage->saveObjectToFile($storageKey, $temporaryFilePath)) {
                return null;
            }
            return $this->buildFileDigest($temporaryFilePath);
        } finally {
            $this->deleteTemporaryFile($temporaryFilePath);
        }
    }

    /**
     * @param array<string, mixed> $blobRow
     */
    protected function copyObjectsOfBlob(array $blobRow, ObjectStorage $sourceObjectStorage, ObjectStorage $targetObjectStorage, bool $isDryRun, bool $isExistingVerified, DriveObjectImportReport $driveObjectImportReport): void
    {
        $driveBlobId = (int)$blobRow['id'];
        $storageKey = (string)$blobRow['storageKey'];
        $state = (string)$blobRow['state'];
        if (in_array($state, static::STATES_WITHOUT_OBJECT, true)) {
            $driveObjectImportReport->skippedBlobs++;
            return;
        }
        $isObjectRequired = in_array($state, DriveReconcileService::STATES_WITH_OBJECT, true);
        $expectedSizeBytes = (int)$blobRow['sizeBytes'];
        $expectedSha256 = $blobRow['sha256'] !== null && $blobRow['sha256'] !== '' ? strtolower((string)$blobRow['sha256']) : null;
        try {
            $targetObject = $targetObjectStorage->headObject($storageKey);
            if ($targetObject !== null) {
                $this->checkPresentObject($driveBlobId, $storageKey, (int)$targetObject->size, $expectedSizeBytes, $expectedSha256, $targetObjectStorage, $isExistingVerified, $driveObjectImportReport);
            } else {
                $this->copyBlobObject($driveBlobId, $storageKey, $blobRow['contentType'] !== null ? (string)$blobRow['contentType'] : null, $expectedSizeBytes, $expectedSha256, $isObjectRequired, $sourceObjectStorage, $targetObjectStorage, $isDryRun, $driveObjectImportReport);
            }
        } catch (Throwable $throwable) {
            $driveObjectImportReport->failedObjects++;
            $driveObjectImportReport->lines[] = sprintf('blob %d (%s): failed: %s', $driveBlobId, $storageKey, $throwable->getMessage());
        }
        foreach ($this->buildDerivedStorageKeys($storageKey) as $derivedStorageKey) {
            try {
                $this->copyDerivedObject($driveBlobId, $derivedStorageKey, $sourceObjectStorage, $targetObjectStorage, $isDryRun, $driveObjectImportReport);
            } catch (Throwable $throwable) {
                $driveObjectImportReport->failedDerivedObjects++;
                $driveObjectImportReport->lines[] = sprintf('blob %d: derived object %s failed: %s', $driveBlobId, $derivedStorageKey, $throwable->getMessage());
            }
        }
    }

    protected function checkPresentObject(int $driveBlobId, string $storageKey, int $targetSizeBytes, int $expectedSizeBytes, ?string $expectedSha256, ObjectStorage $targetObjectStorage, bool $isExistingVerified, DriveObjectImportReport $driveObjectImportReport): void
    {
        if ($targetSizeBytes !== $expectedSizeBytes) {
            $driveObjectImportReport->mismatchedObjects++;
            $driveObjectImportReport->lines[] = sprintf('blob %d (%s): the drive\'s store already holds %d bytes, the blob says %d: left as it is', $driveBlobId, $storageKey, $targetSizeBytes, $expectedSizeBytes);
            return;
        }
        if ($isExistingVerified && $expectedSha256 !== null) {
            $driveStoredObjectDigest = $this->buildStoredObjectDigest($targetObjectStorage, $storageKey);
            if ($driveStoredObjectDigest === null || $driveStoredObjectDigest->sha256 !== $expectedSha256) {
                $driveObjectImportReport->mismatchedObjects++;
                $driveObjectImportReport->lines[] = sprintf('blob %d (%s): the object in the drive\'s store has another sha256: left as it is', $driveBlobId, $storageKey);
                return;
            }
        }
        $driveObjectImportReport->presentObjects++;
    }

    protected function copyBlobObject(int $driveBlobId, string $storageKey, ?string $contentType, int $expectedSizeBytes, ?string $expectedSha256, bool $isObjectRequired, ObjectStorage $sourceObjectStorage, ObjectStorage $targetObjectStorage, bool $isDryRun, DriveObjectImportReport $driveObjectImportReport): void
    {
        if ($isDryRun) {
            $this->checkSourceObjectByHead($driveBlobId, $storageKey, $expectedSizeBytes, $isObjectRequired, $sourceObjectStorage, $driveObjectImportReport);
            return;
        }
        $temporaryFilePath = $this->createTemporaryFilePath();
        try {
            // at most one byte more than the blob says (that byte tells the object differs), reserved against the scratch
            if ($this->downloadObjectUpTo($sourceObjectStorage, $storageKey, $temporaryFilePath, $expectedSizeBytes) === null) {
                if ($isObjectRequired) {
                    $driveObjectImportReport->missingObjects++;
                    $driveObjectImportReport->lines[] = sprintf('blob %d (%s): missing in the source store', $driveBlobId, $storageKey);
                } else {
                    $driveObjectImportReport->skippedBlobs++;
                }
                return;
            }
            $sourceDigest = $this->buildFileDigest($temporaryFilePath);
            if ($sourceDigest->sizeBytes !== $expectedSizeBytes || ($expectedSha256 !== null && $sourceDigest->sha256 !== $expectedSha256)) {
                $driveObjectImportReport->mismatchedObjects++;
                $driveObjectImportReport->lines[] = sprintf(
                    'blob %d (%s): the source object (%d bytes, sha256 %s) differs from the blob (%d bytes, sha256 %s): not copied',
                    $driveBlobId,
                    $storageKey,
                    $sourceDigest->sizeBytes,
                    substr($sourceDigest->sha256, 0, 12),
                    $expectedSizeBytes,
                    $expectedSha256 !== null ? substr($expectedSha256, 0, 12) : 'unknown'
                );
                return;
            }
            $this->writeObjectFromFile($targetObjectStorage, $storageKey, $temporaryFilePath, $contentType, $sourceDigest->sizeBytes);
            $driveObjectImportReport->copiedObjects++;
            $driveObjectImportReport->transferredBytes += $sourceDigest->sizeBytes;
        } finally {
            $this->deleteTemporaryFile($temporaryFilePath);
        }
    }

    /**
     * A derived object is looked up in the source first: most blobs have none, so an absent one costs one HEAD and is
     * never asked of the drive's store. One the source holds is copied unless the drive's store already holds it (never
     * replaced).
     */
    protected function copyDerivedObject(int $driveBlobId, string $derivedStorageKey, ObjectStorage $sourceObjectStorage, ObjectStorage $targetObjectStorage, bool $isDryRun, DriveObjectImportReport $driveObjectImportReport): void
    {
        $sourceObject = $sourceObjectStorage->headObject($derivedStorageKey);
        if ($sourceObject === null) {
            return;
        }
        if ($targetObjectStorage->headObject($derivedStorageKey) !== null) {
            $driveObjectImportReport->presentDerivedObjects++;
            return;
        }
        if ($isDryRun) {
            $driveObjectImportReport->copiedObjects++;
            $driveObjectImportReport->copiedDerivedObjects++;
            $driveObjectImportReport->transferredBytes += (int)$sourceObject->size;
            $driveObjectImportReport->lines[] = sprintf('blob %d: derived object %s to copy', $driveBlobId, $derivedStorageKey);
            return;
        }
        $temporaryFilePath = $this->createTemporaryFilePath();
        try {
            // at most the size its HEAD answered (one byte more tells it changed), reserved against the scratch
            $derivedSizeBytes = $this->downloadObjectUpTo($sourceObjectStorage, $derivedStorageKey, $temporaryFilePath, (int)$sourceObject->size);
            if ($derivedSizeBytes === null) {
                return;
            }
            if ($derivedSizeBytes !== (int)$sourceObject->size) {
                throw new InternalErrorException(sprintf('the source store delivered %d bytes for %s, its HEAD said %d', $derivedSizeBytes, $derivedStorageKey, (int)$sourceObject->size));
            }
            $this->writeObjectFromFile($targetObjectStorage, $derivedStorageKey, $temporaryFilePath, null, $derivedSizeBytes);
            $driveObjectImportReport->copiedObjects++;
            $driveObjectImportReport->copiedDerivedObjects++;
            $driveObjectImportReport->transferredBytes += $derivedSizeBytes;
            $driveObjectImportReport->lines[] = sprintf('blob %d: derived object %s copied', $driveBlobId, $derivedStorageKey);
        } finally {
            $this->deleteTemporaryFile($temporaryFilePath);
        }
    }

    /** Dry run: the source object by HEAD, its existence and size against the blob (no bytes read) */
    protected function checkSourceObjectByHead(int $driveBlobId, string $storageKey, int $expectedSizeBytes, bool $isObjectRequired, ObjectStorage $sourceObjectStorage, DriveObjectImportReport $driveObjectImportReport): void
    {
        $sourceObject = $sourceObjectStorage->headObject($storageKey);
        if ($sourceObject === null) {
            if ($isObjectRequired) {
                $driveObjectImportReport->missingObjects++;
                $driveObjectImportReport->lines[] = sprintf('blob %d (%s): missing in the source store', $driveBlobId, $storageKey);
            } else {
                $driveObjectImportReport->skippedBlobs++;
            }
            return;
        }
        if ((int)$sourceObject->size !== $expectedSizeBytes) {
            $driveObjectImportReport->mismatchedObjects++;
            $driveObjectImportReport->lines[] = sprintf('blob %d (%s): the source object has %d bytes, the blob says %d: would not be copied', $driveBlobId, $storageKey, (int)$sourceObject->size, $expectedSizeBytes);
            return;
        }
        $driveObjectImportReport->copiedObjects++;
        $driveObjectImportReport->transferredBytes += $expectedSizeBytes;
    }

    /** Writes and reads the size back; a size that differs fails the blob */
    protected function writeObjectFromFile(ObjectStorage $targetObjectStorage, string $storageKey, string $filePath, ?string $contentType, int $expectedSizeBytes): void
    {
        $targetObjectStorage->putObjectFromFile($storageKey, $filePath, $contentType);
        $writtenObject = $targetObjectStorage->headObject($storageKey);
        if ($writtenObject === null || (int)$writtenObject->size !== $expectedSizeBytes) {
            throw new InternalErrorException(sprintf('the drive\'s store answers %s bytes for %s after the write, %d were sent', $writtenObject?->size ?? 'no object', $storageKey, $expectedSizeBytes));
        }
    }

    /**
     * The derived objects a blob may have next to it (never the pending marker of a conversion in flight)
     *
     * @return string[]
     */
    protected function buildDerivedStorageKeys(string $storageKey): array
    {
        return [
            DriveOfficeRenditionsService::buildRenditionStorageKey($storageKey),
            DriveOfficeRenditionsService::buildFailureMarkerStorageKey($storageKey),
            DriveBlobsService::buildSanitizedSvgStorageKey($storageKey),
        ];
    }

    protected function buildFileDigest(string $filePath): DriveStoredObjectDigest
    {
        clearstatcache(true, $filePath);
        return DriveStoredObjectDigest::create((int)filesize($filePath), (string)hash_file('sha256', $filePath));
    }

    protected function getSourceObjectStorage(string $sourceStoreName): ObjectStorage
    {
        $driveBlobsService = $this->getDriveBlobsService();
        if (strtolower($sourceStoreName) === strtolower($driveBlobsService->getObjectStorageName())) {
            throw new InternalErrorException(sprintf('The source store "%s" is the drive\'s own store: name the store of the old bucket.', $sourceStoreName));
        }
        $activeTenant = DriveTenantContextService::instance()->getActiveTenantIfMultiTenant();
        if ($activeTenant !== null && !in_array($sourceStoreName, $activeTenant->sourceStores, true)) {
            // multi-tenant: only a store the tenant's entry lists as its own source (sourceStores)
            throw new InternalErrorException(sprintf('The source store "%s" is not a source store of this tenant (sourceStores).', $sourceStoreName));
        }
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $sourceObjectStorage = $objectStorageService->getObjectStorage($sourceStoreName);
        if ($sourceObjectStorage === null) {
            throw new InternalErrorException((string)($objectStorageService->getObjectStorageNotConfiguredReason($sourceStoreName) ?? sprintf('The source store "%s" is not configured.', $sourceStoreName)));
        }
        if ($activeTenant !== null && !$sourceObjectStorage instanceof StreamingObjectStorage) {
            // multi-tenant: every copy is bounded by ranged reads; a store that reads only whole objects is refused
            throw new InternalErrorException(sprintf('The source store "%s" cannot read in ranges (StreamingObjectStorage): refused in multi-tenant mode.', $sourceStoreName));
        }
        $sourceSettings = $objectStorageService->getObjectStorageSettings($sourceStoreName);
        $targetSettings = $driveBlobsService->getObjectStorageSettings();
        if ($sourceSettings->driver === $targetSettings->driver
            && $sourceSettings->endpoint === $targetSettings->endpoint
            && $sourceSettings->bucket === $targetSettings->bucket
            && $sourceSettings->path === $targetSettings->path
            && trim((string)$sourceSettings->prefix, '/') === trim((string)$targetSettings->prefix, '/')) {
            throw new InternalErrorException(sprintf('The source store "%s" points at the drive\'s own bucket and prefix.', $sourceStoreName));
        }
        return $sourceObjectStorage;
    }

    protected function createTemporaryFilePath(): string
    {
        $temporaryFilePath = DriveTenantContextService::instance()->createTemporaryFile('drive-import-');
        if ($temporaryFilePath === false) {
            throw new InternalErrorException('No temporary file for the object copy.');
        }
        return $temporaryFilePath;
    }

    protected function deleteTemporaryFile(string $temporaryFilePath): void
    {
        if (is_file($temporaryFilePath)) {
            unlink($temporaryFilePath);
        }
        DriveTenantContextService::instance()->releaseScratchBytes();
    }

    /**
     * Downloads an object to a temporary file: `$maxBytes + 1` bytes reserved against the pod's scratch first (a
     * refusal throws: nothing is written), then at most that many written, every write checked
     * ({@see DriveBlobsService::copyObjectToFileUpTo()}). Answers the bytes written, null when the object is missing.
     * The reservation ends with {@see deleteTemporaryFile()}.
     *
     * @throws InternalErrorException
     */
    protected function downloadObjectUpTo(ObjectStorage $sourceObjectStorage, string $storageKey, string $temporaryFilePath, int $maxBytes): ?int
    {
        $localScratchBytes = $this->getDriveBlobsService()->findLocalScratchBytes();
        if (!DriveTenantContextService::instance()->reserveScratchBytes($maxBytes + 1, $localScratchBytes ?? PHP_INT_MAX)) {
            throw new InternalErrorException(sprintf('not enough local room to copy %s now (needs %d bytes)', $storageKey, $maxBytes + 1));
        }
        return DriveBlobsService::copyObjectToFileUpTo($sourceObjectStorage, $storageKey, $temporaryFilePath, $maxBytes);
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}

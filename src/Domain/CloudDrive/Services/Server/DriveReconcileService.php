<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The reconcile run of the service's side: the database and the bucket are restored at different
 * moments, so rows may point at objects that are gone. Every blob that should have an object (RELEASED, PENDING,
 * STAGED, SCAN_FAILED) is checked against the store; a missing object is reported with the versions and nodes on it,
 * and with `$isApplied` the blob becomes FAILED with `STORE_OBJECT_MISSING` (a read then answers 404 instead of a store
 * error). With `$isContentVerified` every present object is read (streamed) and its size and sha256 compared with the
 * blob (after an import of objects, docs/operations.md › Import of a 0.9 drive); a differing one is reported and with
 * `$isApplied` marked FAILED with `CONTENT_MISMATCH`. The host's side (links to nodes the service does not know) is the host's reconcile, fed by K6 / D5 / C7.
 */
class DriveReconcileService extends Service
{
    public const int BATCH_SIZE = 500;

    /** @var string[] the states whose blob has an object in the store */
    public const array STATES_WITH_OBJECT = [DriveBlob::STATE_RELEASED, DriveBlob::STATE_PENDING, DriveBlob::STATE_STAGED, DriveBlob::STATE_SCAN_FAILED];

    /**
     * @return string[] one line per blob whose object is missing, then a summary line
     */
    public function reconcileBlobObjects(bool $isApplied, int $maxBlobs = 100000, bool $isContentVerified = false): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $objectStorage = $driveBlobsService->getObjectStorage();
        $resultLines = [];
        $checkedCount = 0;
        $missingCount = 0;
        $mismatchedCount = 0;
        /** @var DriveObjectImportService $driveObjectImportService */
        $driveObjectImportService = DDDService::instance()->getService(DriveObjectImportService::class);
        $afterDriveBlobId = 0;
        while ($checkedCount < $maxBlobs) {
            $blobRows = $connection->fetchAllAssociative(
                'SELECT "id", "driveSpaceId", "storageKey", "state", "sizeBytes", "sha256" FROM "' . DBDriveBlobModel::getTableName() . '" WHERE "id" > ? AND "state" IN (?) ORDER BY "id" LIMIT ' . self::BATCH_SIZE,
                [$afterDriveBlobId, self::STATES_WITH_OBJECT],
                [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::STRING]
            );
            if ($blobRows === []) {
                break;
            }
            foreach ($blobRows as $blobRow) {
                $afterDriveBlobId = (int)$blobRow['id'];
                $checkedCount++;
                $storedObject = $objectStorage->headObject((string)$blobRow['storageKey']);
                if ($storedObject !== null) {
                    if ($isContentVerified && !$this->isStoredContentOfBlob($driveObjectImportService, $objectStorage, $blobRow)) {
                        $mismatchedCount++;
                        $resultLines[] = sprintf(
                            'blob %d (space %d, %s): object differs from the blob (size or sha256)%s',
                            (int)$blobRow['id'],
                            (int)$blobRow['driveSpaceId'],
                            (string)$blobRow['state'],
                            $isApplied ? ' → FAILED (CONTENT_MISMATCH)' : ''
                        );
                        if ($isApplied) {
                            $connection->executeStatement(
                                'UPDATE "' . DBDriveBlobModel::getTableName() . '" SET "state" = ?, "stateReason" = ?, "stateReasonCode" = ? WHERE "id" = ? AND "state" = ?',
                                [DriveBlob::STATE_FAILED, 'the object differs from the blob (reconcile)', DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH, (int)$blobRow['id'], (string)$blobRow['state']]
                            );
                        }
                    }
                    continue;
                }
                $missingCount++;
                $versionRows = $connection->fetchAllAssociative(
                    'SELECT "id", "driveNodeId" FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "driveBlobId" = ? ORDER BY "id"',
                    [(int)$blobRow['id']]
                );
                $resultLines[] = sprintf(
                    'blob %d (space %d, %s): object missing; versions [%s], nodes [%s]%s',
                    (int)$blobRow['id'],
                    (int)$blobRow['driveSpaceId'],
                    (string)$blobRow['state'],
                    implode(', ', array_column($versionRows, 'id')),
                    implode(', ', array_unique(array_column($versionRows, 'driveNodeId'))),
                    $isApplied ? ' → FAILED (STORE_OBJECT_MISSING)' : ''
                );
                if ($isApplied) {
                    $connection->executeStatement(
                        'UPDATE "' . DBDriveBlobModel::getTableName() . '" SET "state" = ?, "stateReason" = ?, "stateReasonCode" = ? WHERE "id" = ? AND "state" = ?',
                        [DriveBlob::STATE_FAILED, 'the object is missing in the store (reconcile)', DriveBlob::STATE_REASON_CODE_STORE_OBJECT_MISSING, (int)$blobRow['id'], (string)$blobRow['state']]
                    );
                }
            }
        }
        $resultLines[] = sprintf(
            'reconcile: %d blobs checked, %d without their object%s%s',
            $checkedCount,
            $missingCount,
            $isContentVerified ? sprintf(', %d with other content (size, sha256 compared)', $mismatchedCount) : '',
            $isApplied ? ' (marked FAILED)' : ' (report only; --apply marks them)'
        );
        return $resultLines;
    }

    /**
     * @param array<string, mixed> $blobRow
     */
    protected function isStoredContentOfBlob(DriveObjectImportService $driveObjectImportService, ObjectStorage $objectStorage, array $blobRow): bool
    {
        $driveStoredObjectDigest = $driveObjectImportService->buildStoredObjectDigest($objectStorage, (string)$blobRow['storageKey']);
        if ($driveStoredObjectDigest === null || $driveStoredObjectDigest->sizeBytes !== (int)$blobRow['sizeBytes']) {
            return false;
        }
        $expectedSha256 = $blobRow['sha256'] !== null && $blobRow['sha256'] !== '' ? strtolower((string)$blobRow['sha256']) : null;
        return $expectedSha256 === null || $expectedSha256 === $driveStoredObjectDigest->sha256;
    }
}

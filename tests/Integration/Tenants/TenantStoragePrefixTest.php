<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreProbeResult;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveStoreProbeService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\S3CompatibleObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;

/**
 * A tenant with a key prefix in a bucket that holds other data of the same owner: every object of the drive lies
 * below the prefix, and no listing, sweep, probe or deletion ever lists, touches or deletes an object outside it.
 */
class TenantStoragePrefixTest extends MultiTenantApiTestCase
{
    public const string PREFIX = 'owner/drive/';

    /** Objects of the owner beside the drive: outside the prefix, one with a name that starts like it */
    public const array FOREIGN_KEYS = ['owner/other/report.txt', 'owner/drive-archive/old.txt', 'root-object.txt'];

    public static function getTenantStoragePrefix(string $tenantId): string
    {
        return $tenantId === 'tenant-a' ? self::PREFIX : '';
    }

    public function testNoListingSweepProbeOrDeletionLeavesThePrefix(): void
    {
        $bucketStorage = $this->createBucketStorage('tenant-a');
        foreach ($bucketStorage->listObjects('', 1000)->getElements() as $leftObject) {
            $bucketStorage->deleteObject($leftObject->key);
        }
        foreach (self::FOREIGN_KEYS as $foreignKey) {
            $bucketStorage->putObject($foreignKey, 'not the drive\'s', 'text/plain');
        }
        $foreignUploadIds = [
            'owner/other/upload.bin' => $bucketStorage->createMultipartUpload('owner/other/upload.bin'),
            'root-upload.bin' => $bucketStorage->createMultipartUpload('root-upload.bin'),
        ];

        // the drive's own object lies below the prefix
        $driveSpace = $this->createSpaceAs('tenant-a', 'prefix-space');
        $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'inside.txt', 'content inside the prefix');
        $storageKey = (string)$this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT b."storageKey" FROM "' . DBDriveBlobModel::getTableName() . '" b ORDER BY b."id" DESC LIMIT 1'
        ));
        $this->assertNotSame('', $storageKey);
        $this->assertTrue($bucketStorage->objectExists(self::PREFIX . $storageKey), 'the blob is below the prefix');
        $this->assertFalse($bucketStorage->objectExists($storageKey), 'and not at the bucket root');
        // an object of the owner with the drive's relative key, outside the prefix
        $bucketStorage->putObject($storageKey, 'the owner\'s own object of the same name', 'text/plain');

        $this->runInTenant('tenant-a', function () use ($foreignUploadIds): void {
            /** @var DriveBlobsService $driveBlobsService */
            $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
            $objectStorage = $driveBlobsService->getObjectStorage();
            $listedKeys = array_map(static fn ($object): string => $object->key, $objectStorage->listObjects('', 1000)->getElements());
            foreach ([...self::FOREIGN_KEYS, ...array_keys($foreignUploadIds)] as $foreignKey) {
                $this->assertNotContains($foreignKey, $listedKeys);
                $this->assertNotContains(substr($foreignKey, strlen(self::PREFIX)), $listedKeys);
            }
            $listedUploadIds = array_map(static fn ($upload): string => $upload->uploadId, $objectStorage->listMultipartUploads('', 1000)->getElements());
            $this->assertSame([], array_values(array_intersect($listedUploadIds, array_values($foreignUploadIds))), 'no foreign multipart upload is listed');

            /** @var DriveMaintenanceService $driveMaintenanceService */
            $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
            // every unfinished multipart upload counts as expired: only the drive's own may be aborted
            $driveMaintenanceService->abortUnfinishedMultipartUploads(false, time() + 10 * 365 * 86400);
            $driveMaintenanceService->sweepUploadAttempts(false);
            $driveMaintenanceService->sweepBlobs(false);

            /** @var DriveStoreProbeService $driveStoreProbeService */
            $driveStoreProbeService = DDDService::instance()->getService(DriveStoreProbeService::class);
            $driveStoreProbeResults = $driveStoreProbeService->probeConfiguredStore();
            $this->assertSame(DriveStoreProbeResult::OUTCOME_PASS, $driveStoreProbeResults->findResult(DriveStoreProbeService::CHECK_CLEANUP)?->outcome);
        });

        $bucketUploadIds = array_map(static fn ($upload): string => $upload->uploadId, $bucketStorage->listMultipartUploads('', 1000)->getElements());
        foreach ($foreignUploadIds as $foreignKey => $foreignUploadId) {
            $this->assertContains($foreignUploadId, $bucketUploadIds, 'the owner\'s multipart upload ' . $foreignKey . ' is still open');
        }
        $this->assertSame([], array_map(static fn ($object): string => $object->key, $bucketStorage->listObjects('_probe/', 1000)->getElements()), 'the probe wrote nothing at the root');

        // erasing the space deletes the drive's object, never the owner's object of the same relative key
        $this->runInTenant('tenant-a', function () use ($driveSpace): void {
            /** @var DriveMaintenanceService $driveMaintenanceService */
            $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
            /** @var DriveSpacesService $driveSpacesService */
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('test'), $driveMaintenanceService->eraseSpace(...), $driveSpacesService->find((int)$driveSpace['id'], false));
        });
        $this->assertFalse($bucketStorage->objectExists(self::PREFIX . $storageKey), 'the drive\'s object is deleted');
        $this->assertTrue($bucketStorage->objectExists($storageKey), 'the owner\'s object of the same relative key is untouched');
        foreach (self::FOREIGN_KEYS as $foreignKey) {
            $this->assertSame('not the drive\'s', $bucketStorage->getObjectContent($foreignKey), $foreignKey . ' is untouched');
        }
        foreach ($foreignUploadIds as $foreignKey => $foreignUploadId) {
            $bucketStorage->abortMultipartUpload($foreignKey, $foreignUploadId);
        }
    }

    /** The whole bucket of a tenant, without a prefix: what the owner sees */
    protected function createBucketStorage(string $tenantId): ObjectStorage
    {
        return new S3CompatibleObjectStorage(static::buildBucketSettings(static::getTenantBucket($tenantId)));
    }
}

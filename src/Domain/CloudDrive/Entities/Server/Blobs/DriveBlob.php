<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Blobs;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob as ClientDriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlob;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;

/**
 * The server's binding of {@see ClientDriveBlob} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveBlob::newInstance()`, sets and relations give this class;
 * server code never uses `new`. One column is the server's own: `uploadAttemptsSweepAfter`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['storageKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'sha256'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'expiresAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'idempotencyKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['uploadAttemptsSweepAfter'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveBlob::class)]
class DriveBlob extends ClientDriveBlob
{
    use DriveServerEntityTrait;

    /**
     * @var DateTime|null Set before every single-PUT attempt ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::writeUploadContent()}):
     * from this moment the maintenance deletes the attempt objects below the blob's attempt prefix that the row does not
     * point at, then clears it. Never answered.
     */
    #[HideProperty]
    #[Ignore]
    public ?DateTime $uploadAttemptsSweepAfter = null;
}

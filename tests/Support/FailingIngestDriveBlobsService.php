<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use RuntimeException;

/** An ingest of a blob without a version that fails on the way (a read cut short); optionally its retry state too */
class FailingIngestDriveBlobsService extends DriveBlobsService
{
    public bool $isRetryStateUnwritable = false;

    public function ingestCompletedBlobOfJob(int $driveBlobId, ?string $fileName, string $audience): ?DriveBlob
    {
        throw new InternalErrorException(sprintf('Drive blob %d: the store delivered 1 of 3 bytes.', $driveBlobId));
    }

    public function markIngestFailedForRetry(int $driveBlobId, string $reason): void
    {
        if ($this->isRetryStateUnwritable) {
            throw new RuntimeException('the database is away');
        }
        parent::markIngestFailedForRetry($driveBlobId, $reason);
    }
}

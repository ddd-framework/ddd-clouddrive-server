<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The blobs service of the suite whose store answers an older state of the self-healing ({@see StaleStateReadingObjectStorage}) */
#[Exclude]
class StaleStateReadingDriveBlobsService extends DriveBlobsService
{
    public function __construct(public StaleStateReadingObjectStorage $staleStateReadingObjectStorage)
    {
    }

    public function getObjectStorage(): ObjectStorage
    {
        return $this->staleStateReadingObjectStorage;
    }
}

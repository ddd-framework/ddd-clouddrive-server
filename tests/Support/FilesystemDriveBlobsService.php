<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;

/** The blob store as a directory of the test (no container, no tenant) */
class FilesystemDriveBlobsService extends DriveBlobsService
{
    public function __construct(public string $storeDirectory)
    {
    }

    public function getObjectStorage(): ObjectStorage
    {
        return new FilesystemObjectStorage($this->storeDirectory);
    }
}

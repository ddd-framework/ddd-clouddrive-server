<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;

/** The blobs service with a given store and a given configured scratch room (a test of the scratch reservations) */
class ScratchTestDriveBlobsService extends DriveBlobsService
{
    public function __construct(public ObjectStorage $testObjectStorage, public ?int $podScratchBytes)
    {
    }

    public function getObjectStorage(): ObjectStorage
    {
        return $this->testObjectStorage;
    }

    public function findConfiguredScratchBytes(): ?int
    {
        return $this->podScratchBytes;
    }
}

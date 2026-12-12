<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;

/** The blob ingest handler on a blobs service of the test's choice */
class ServiceOverrideDriveIngestBlobHandler extends DriveIngestBlobHandler
{
    public ?DriveBlobsService $driveBlobsServiceOverride = null;

    protected function getDriveBlobsService(): DriveBlobsService
    {
        return $this->driveBlobsServiceOverride ?? parent::getDriveBlobsService();
    }
}

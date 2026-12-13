<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The self-healing of the suite whose state lies in a store that answers an older state than the one written */
#[Exclude]
class StaleStateReadingDriveIndexHealingService extends DriveIndexHealingService
{
    public function __construct(public StaleStateReadingDriveBlobsService $staleStateReadingDriveBlobsService)
    {
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        return $this->staleStateReadingDriveBlobsService;
    }
}

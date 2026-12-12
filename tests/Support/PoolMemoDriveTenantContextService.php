<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;

/** The tenant context of a web pool (identity memo in the cache) in a CLI test, on a control store of the test's choice */
class PoolMemoDriveTenantContextService extends DriveTenantContextService
{
    public ?DriveControlStoreService $driveControlStoreServiceOverride = null;

    protected function isPoolMemoUsedInCli(): bool
    {
        return true;
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        return $this->driveControlStoreServiceOverride ?? parent::getDriveControlStoreService();
    }
}

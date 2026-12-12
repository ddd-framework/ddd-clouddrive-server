<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;

/** A breaker service whose control store cannot be read (its connection is gone) */
class UnreadableStoreDriveTenantBreakerService extends DriveTenantBreakerService
{
    /** A state this process read earlier (the mirror a pod keeps) */
    public function rememberStateReadEarlier(DriveTenantBreakerState $driveTenantBreakerState): void
    {
        $this->statesByTenantId[$driveTenantBreakerState->tenantId] = $driveTenantBreakerState;
    }

    public UnreadableDriveControlStoreService $unreadableDriveControlStoreService;

    public function __construct()
    {
        $this->unreadableDriveControlStoreService = new UnreadableDriveControlStoreService();
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        return $this->unreadableDriveControlStoreService;
    }
}

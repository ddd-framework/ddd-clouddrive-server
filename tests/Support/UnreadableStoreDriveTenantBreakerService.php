<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use RuntimeException;

/** A breaker service whose control store cannot be read (its connection is gone) */
class UnreadableStoreDriveTenantBreakerService extends DriveTenantBreakerService
{
    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        throw new RuntimeException('the control store cannot be reached');
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;

/** The tenant context of a web process (FPM child) in a CLI test, the database identity taken as verified */
class WebProcessDriveTenantContextService extends DriveTenantContextService
{
    /** @param string[] $tenantKeys */
    public function assumeDatabaseIdentitiesVerified(array $tenantKeys): void
    {
        $this->verifiedDatabaseIdentityTenantKeys = $tenantKeys;
    }

    protected function isWebProcess(): bool
    {
        return true;
    }
}

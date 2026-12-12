<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** How often one bookkeeping step of a tenant's queue failed (`<schema>.tenant_bookkeeping_failures`) */
#[Exclude]
class DriveTenantBookkeepingFailureCount
{
    public function __construct(
        public readonly string $tenantId,
        public readonly string $operation,
        public readonly int $failureCount,
    ) {
    }
}

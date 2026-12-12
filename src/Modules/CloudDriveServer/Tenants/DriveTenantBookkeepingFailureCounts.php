<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The failed bookkeeping steps of the tenants' queues, per tenant and operation */
#[Exclude]
class DriveTenantBookkeepingFailureCounts
{
    /** @var DriveTenantBookkeepingFailureCount[] */
    protected array $failureCounts = [];

    public function add(DriveTenantBookkeepingFailureCount $driveTenantBookkeepingFailureCount): void
    {
        $this->failureCounts[] = $driveTenantBookkeepingFailureCount;
    }

    /** @return DriveTenantBookkeepingFailureCount[] */
    public function getElements(): array
    {
        return $this->failureCounts;
    }
}

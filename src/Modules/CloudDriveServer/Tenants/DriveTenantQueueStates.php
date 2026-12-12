<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The queue states of the tenants of one queue, by tenant id */
#[Exclude]
class DriveTenantQueueStates
{
    /** @var DriveTenantQueueState[] by tenant id */
    protected array $statesByTenantId = [];

    public function add(DriveTenantQueueState $driveTenantQueueState): void
    {
        $this->statesByTenantId[$driveTenantQueueState->tenantId] = $driveTenantQueueState;
    }

    /** The state of a tenant; an empty one (no hint, never served, nothing running) when the store has none */
    public function findStateOfTenant(string $tenantId): DriveTenantQueueState
    {
        return $this->statesByTenantId[$tenantId] ?? new DriveTenantQueueState($tenantId);
    }

    public function countRunning(): int
    {
        return array_sum(array_map(static fn (DriveTenantQueueState $state): int => $state->runningCount, $this->statesByTenantId));
    }
}

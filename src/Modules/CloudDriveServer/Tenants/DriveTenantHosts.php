<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The host deployments of a tenant, by `hostId` */
#[Exclude]
class DriveTenantHosts
{
    /** @var DriveTenantHost[] by hostId */
    protected array $hostsByHostId = [];

    public function add(DriveTenantHost $driveTenantHost): void
    {
        $this->hostsByHostId[$driveTenantHost->hostId] = $driveTenantHost;
    }

    public function findByHostId(string $hostId): ?DriveTenantHost
    {
        return $this->hostsByHostId[$hostId] ?? null;
    }

    public function remove(string $hostId): void
    {
        unset($this->hostsByHostId[$hostId]);
    }

    /** @return DriveTenantHost[] */
    public function getElements(): array
    {
        return array_values($this->hostsByHostId);
    }
}

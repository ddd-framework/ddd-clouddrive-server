<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The served tenants of a registry, by id, in file order */
#[Exclude]
class DriveTenants
{
    /** @var DriveTenant[] by tenant id */
    protected array $tenantsById = [];

    public function add(DriveTenant $driveTenant): void
    {
        $this->tenantsById[$driveTenant->id] = $driveTenant;
    }

    public function replace(DriveTenant $driveTenant): void
    {
        $this->tenantsById[$driveTenant->id] = $driveTenant;
    }

    public function remove(string $tenantId): void
    {
        unset($this->tenantsById[$tenantId]);
    }

    public function findById(string $tenantId): ?DriveTenant
    {
        return $this->tenantsById[$tenantId] ?? null;
    }

    /** @return DriveTenant[] */
    public function getElements(): array
    {
        return array_values($this->tenantsById);
    }

    /** @return string[] */
    public function getIds(): array
    {
        return array_keys($this->tenantsById);
    }

    public function count(): int
    {
        return count($this->tenantsById);
    }
}

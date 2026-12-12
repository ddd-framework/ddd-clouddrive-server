<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantShare;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantShares;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The web shares of the served tenants of a registry (multi-tenant admission; plain PHP for the `admit` pool) */
#[Exclude]
class DriveAdmissionTenantShares
{
    /** @var DriveTenantShare[] by tenant id */
    protected array $webSharesByTenantId = [];

    public static function fromRegistry(DriveTenantRegistry $driveTenantRegistry): static
    {
        $driveAdmissionTenantShares = new static();
        foreach ($driveTenantRegistry->tenants->getElements() as $driveTenant) {
            if ($driveTenant->isEnabled) {
                $driveAdmissionTenantShares->webSharesByTenantId[$driveTenant->id] = $driveTenant->shares->findShareOfPool(DriveTenantShare::POOL_WEB);
            }
        }
        return $driveAdmissionTenantShares;
    }

    public function setShareOfTenant(string $tenantId, DriveTenantShare $driveTenantShare): void
    {
        $this->webSharesByTenantId[$tenantId] = $driveTenantShare;
    }

    public function getReservedOfTenant(string $tenantId): int
    {
        return ($this->webSharesByTenantId[$tenantId] ?? null)?->reserved ?? 0;
    }

    /** A tenant without an entry gets the default burst ({@see DriveTenantShares::DEFAULT_BURST}) */
    public function getBurstOfTenant(string $tenantId): int
    {
        return ($this->webSharesByTenantId[$tenantId] ?? null)?->burst ?? DriveTenantShares::DEFAULT_BURST;
    }

    /** @return string[] */
    public function getTenantIds(): array
    {
        return array_keys($this->webSharesByTenantId);
    }
}

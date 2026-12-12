<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The shares of a tenant by pool; a pool without an entry is reserved 0, burst 1 */
#[Exclude]
class DriveTenantShares
{
    public const int DEFAULT_BURST = 1;

    /** @var DriveTenantShare[] by pool */
    protected array $sharesByPool = [];

    public function add(DriveTenantShare $driveTenantShare): void
    {
        $this->sharesByPool[$driveTenantShare->pool] = $driveTenantShare;
    }

    public function findShareOfPool(string $pool): DriveTenantShare
    {
        return $this->sharesByPool[$pool] ?? new DriveTenantShare($pool, 0, self::DEFAULT_BURST);
    }

    /** @return DriveTenantShare[] */
    public function getElements(): array
    {
        return array_values($this->sharesByPool);
    }
}

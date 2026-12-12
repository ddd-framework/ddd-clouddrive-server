<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The context public keys of one host deployment (several during a rotation) */
#[Exclude]
class DriveTenantContextKeys
{
    /** @var DriveTenantContextKey[] */
    protected array $contextKeys = [];

    public function add(DriveTenantContextKey $driveTenantContextKey): void
    {
        $this->contextKeys[] = $driveTenantContextKey;
    }

    /** @return DriveTenantContextKey[] */
    public function getElements(): array
    {
        return $this->contextKeys;
    }
}

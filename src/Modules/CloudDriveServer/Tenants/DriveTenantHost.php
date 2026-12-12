<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A host deployment of a tenant: its `hostId` (unique over the whole file), credentials and context keys */
#[Exclude]
class DriveTenantHost
{
    public function __construct(
        public readonly string $hostId,
        public readonly DriveTenantCredentials $credentials,
        public readonly DriveTenantContextKeys $contextKeys,
    ) {
    }
}

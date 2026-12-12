<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What a credential resolves to: exactly one tenant, one host deployment and one kind — or the platform (monitoring)
 * with no tenant.
 */
#[Exclude]
class DriveTenantCredentialMatch
{
    public function __construct(
        public readonly ?string $tenantId,
        public readonly ?string $hostId,
        public readonly string $kind,
        public readonly bool $isPlatform = false,
    ) {
    }
}

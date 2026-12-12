<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What a web pool shares of the tenant file between requests (APCu): the registry, its source digest, its check */
#[Exclude]
class DriveTenantRegistrySharedState
{
    public function __construct(
        public readonly DriveTenantRegistry $registry,
        public readonly string $sourceDigest,
        public readonly int $checkedAt,
    ) {
    }
}

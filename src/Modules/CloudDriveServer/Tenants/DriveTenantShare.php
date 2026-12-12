<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A tenant's share of one pool: `web` (FPM slots of a pod) or a queue (`drive_ingest`, `drive_ingest_bulk`,
 * `drive_render`, `drive_transfer`; concurrent jobs). `reserved` is served before any burst work of other tenants,
 * `burst` (≥ reserved) is the most the tenant holds at once.
 */
#[Exclude]
class DriveTenantShare
{
    public const string POOL_WEB = 'web';

    public function __construct(
        public readonly string $pool,
        public readonly int $reserved,
        public readonly int $burst,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One credential of a tenant's host deployment: its kind (`NORMAL`, `READ_ONLY`, `TRANSFER`) and the lowercase hex
 * SHA-256 of its exact bytes. The tenant file never holds a credential itself.
 */
#[Exclude]
class DriveTenantCredential
{
    public function __construct(
        public readonly string $kind,
        public readonly string $sha256,
    ) {
    }
}

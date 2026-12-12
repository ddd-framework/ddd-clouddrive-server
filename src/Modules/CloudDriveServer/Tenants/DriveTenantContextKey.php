<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** An Ed25519 public key a host signs its call contexts with: `kid` and the raw 32-byte key in standard base64 */
#[Exclude]
class DriveTenantContextKey
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $publicKeyBase64,
    ) {
    }
}

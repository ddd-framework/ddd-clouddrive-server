<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** One entry of `CLOUDDRIVE_SERVER_API_KEYS`: host, kind and the SHA-256 of the credential (single-tenant mode) */
#[Exclude]
class DriveServiceCredentialEntry
{
    public function __construct(
        public readonly string $hostId,
        public readonly string $kind,
        public readonly string $sha256,
    ) {
    }
}

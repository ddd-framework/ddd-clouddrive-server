<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * An entry of the tenant file that is not served (docs/operations.md › Tenants › Skipped entries): its id (or
 * `#<index>` when it has none) and a reason code. Platform-only: logs, metrics with the platform credential, never a
 * tenant's answer.
 */
#[Exclude]
class DriveTenantSkippedEntry
{
    public function __construct(
        public readonly string $tenantIdOrIndex,
        public readonly string $reason,
        public readonly string $detail = '',
        /**
         * @var string[] `SECRET_BINDING_MISMATCH` only: the credential hashes of the entry's hosts. Their caller is
         * answered 503 `TENANT_UNAVAILABLE` (the secrets and the file change at different moments, §2.3), never served.
         */
        public readonly array $pendingCredentialHashes = [],
        /** The entry says `enabled: false`: never served, not even by a previous generation */
        public readonly bool $isEntryDisabled = false,
    ) {
    }
}

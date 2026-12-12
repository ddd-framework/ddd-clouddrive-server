<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Per-tenant ceilings (`limits` of the entry); null = the platform's own limit only. `maxFileBytes` stops an ingest or
 * import stream, `requestsPerMinute` is a per-pod web limit of the gateway.
 */
#[Exclude]
class DriveTenantLimits
{
    public const array FIELD_NAMES = ['maxFileBytes', 'renditionScratchBytes', 'webScratchBytes', 'requestsPerMinute'];

    public function __construct(
        public readonly ?int $maxFileBytes = null,
        public readonly ?int $renditionScratchBytes = null,
        public readonly ?int $webScratchBytes = null,
        public readonly ?int $requestsPerMinute = null,
    ) {
    }
}

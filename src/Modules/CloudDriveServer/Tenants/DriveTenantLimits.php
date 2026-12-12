<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Per-tenant ceilings (`limits` of the entry); null = the platform's own limit only (docs/operations.md › Tenants ›
 * Limits):
 * - `maxFileBytes` caps every space's largest file (uploads are refused above it) and an ingest refuses a stored
 *   object above it;
 * - `webScratchBytes` is the room of the tenant's temp files in one web pod (all its FPM children together); no web
 *   path writes tenant bytes to scratch in this release (ingests run in consumers, archives stream), so it is read
 *   by nothing yet;
 * - `requestsPerMinute` is counted per pod at the gateway's admission (429 above it);
 * - `renditionScratchBytes` is the size of a converter sandbox's tmpfs; renditions are off in multi-tenant mode until
 *   the per-job sandbox is wired, so it is read by nothing yet.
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

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Per-tenant ceilings (`limits` of the entry); null = the platform's own limit only (docs/operations.md › Tenants ›
 * Limits):
 * - `maxFileBytes` caps every space's largest file (uploads are refused above it) and an ingest refuses a stored
 *   object above it;
 * - `webScratchBytes` is the room of the tenant's temp files in one web pod (all its FPM children together); a text
 *   merge (the only web path that writes tenant bytes to scratch: ingests run in consumers, archives stream) is
 *   refused when less room is left than it needs;
 * - `requestsPerMinute` is counted per pod at the gateway's admission (429 above it): the tenant's interactive calls;
 * - `backgroundRequestsPerMinute` (calls with `X-Drive-Call-Class: background`: workers, commands, agent tool runs) and
 *   `previewRequestsPerMinute` (preview reads: a delivery and its E3 issue sent as `preview`) are budgets of their own,
 *   counted apart, so a folder page of tiles or a wave of tool runs never uses up the interactive budget; null = the
 *   default of {@see \DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveTenantRequestRate::findRequestsPerMinuteOfBudget()}
 *   (background: `requestsPerMinute`; preview: at least
 *   {@see \DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE});
 * - `renditionScratchBytes` is the size of the tmpfs of each of the tenant's rendition jobs (the converter sandbox,
 *   DriveConverterIsolationService::findSandboxScratchBytes()); null = `officeRenditions.sandboxScratchBytes`.
 */
#[Exclude]
class DriveTenantLimits
{
    public const array FIELD_NAMES = ['maxFileBytes', 'renditionScratchBytes', 'webScratchBytes', 'requestsPerMinute', 'backgroundRequestsPerMinute', 'previewRequestsPerMinute'];

    public function __construct(
        public readonly ?int $maxFileBytes = null,
        public readonly ?int $renditionScratchBytes = null,
        public readonly ?int $webScratchBytes = null,
        public readonly ?int $requestsPerMinute = null,
        public readonly ?int $backgroundRequestsPerMinute = null,
        public readonly ?int $previewRequestsPerMinute = null,
    ) {
    }
}

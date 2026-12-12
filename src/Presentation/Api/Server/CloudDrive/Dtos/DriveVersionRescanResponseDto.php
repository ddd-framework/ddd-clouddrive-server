<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** D3: the blob's state after the scan, or its state now with `isQueued` when the scan was queued (multi-tenant mode) */
class DriveVersionRescanResponseDto extends RestResponseDto
{
    /** @var string The blob's state: after the scan, or its state now (e.g. SCAN_FAILED) while a queued scan waits */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $state = '';

    /** @var bool True when the scan was queued for an ingest consumer instead of run in the request */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isQueued = false;
}

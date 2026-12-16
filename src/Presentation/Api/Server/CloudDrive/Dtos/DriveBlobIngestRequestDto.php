<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K11: complete, scan and check a blob against its space's type policy */
class DriveBlobIngestRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    /** @var string|null The name the type policy and the content sniffing judge */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $fileName = null;

    /**
     * @var int|null Single-tenant the ingest runs inside the call (the call waits anyway). Multi-tenant: how long the
     * call waits for its ingest job, at most 10 s; 0 or none answers at once
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $scanWaitSeconds = null;

    /**
     * @var bool|null false = the blob is released after the type policy without the malware scan (the host shows a
     * connected drive's file whose provider scanned it); only for a blob of an EXTERNAL space (400
     * `NOT_EXTERNAL_SPACE` otherwise). Such a release keeps no scan record (`scanLimitBytes` null): it is never reused
     * for another write, and a copy of it (K15) is scanned in its target. null or true = scanned as always
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $isScanned = null;
}

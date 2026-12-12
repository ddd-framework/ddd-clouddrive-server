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
}

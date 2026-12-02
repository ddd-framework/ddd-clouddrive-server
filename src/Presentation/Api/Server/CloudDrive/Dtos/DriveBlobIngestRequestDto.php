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

    /** @var int|null The ingest runs inside the call; kept for the API (the call waits for it anyway) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $scanWaitSeconds = null;
}

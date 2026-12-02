<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I16-I19: a staged blob (the working-copy token comes in `X-Drive-Token`) */
class DriveStagedBlobRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::PATH, required: false)]
    public ?int $partNumber = null;

    /** @var array<int, array{partNumber: int, etag: string}>|null I18: optional; without it the parts are listed */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $parts = null;
}

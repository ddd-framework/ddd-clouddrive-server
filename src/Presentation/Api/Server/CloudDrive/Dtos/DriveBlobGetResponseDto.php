<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One blob's facts (K10, K11, K16): state, reason code, size, hashes */
class DriveBlobGetResponseDto extends RestResponseDto
{
    /** @var DriveBlob The blob */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveBlob $driveBlob;
}

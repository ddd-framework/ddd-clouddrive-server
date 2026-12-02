<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** F8: the cancelled upload */
class DriveUploadCancelResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $driveBlobId = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $state = '';

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $releasedBytes = 0;
}

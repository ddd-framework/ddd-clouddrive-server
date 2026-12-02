<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** F6: a released blob of a space by its SHA-256 */
class DriveReleasedBlobGetRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    #[Parameter(in: Parameter::PATH, required: true)]
    public string $sha256 = '';
}

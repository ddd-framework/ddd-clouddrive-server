<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K2: a space by its key */
class DriveSpaceKeyRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public string $spaceKey = '';
}

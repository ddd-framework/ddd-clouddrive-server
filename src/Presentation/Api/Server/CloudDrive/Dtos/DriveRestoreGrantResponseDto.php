<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Content\DriveRestoreGrant;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I14: the I19 path and the working-copy token for X-Drive-Token */
class DriveRestoreGrantResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveRestoreGrant $grant;
}

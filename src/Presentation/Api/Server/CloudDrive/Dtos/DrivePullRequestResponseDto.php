<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I15: whether a pull is marked; `wasConsumed` when this call took the mark */
class DrivePullRequestResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isPullRequested = false;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $wasConsumed = false;
}

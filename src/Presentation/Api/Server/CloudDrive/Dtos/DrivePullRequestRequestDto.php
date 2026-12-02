<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I15: marks a pull (`consume` absent/false) or takes the mark (`consume=true`) */
class DrivePullRequestRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $consume = null;
}

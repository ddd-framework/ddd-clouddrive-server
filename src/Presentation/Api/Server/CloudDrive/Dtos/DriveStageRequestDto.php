<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I8: changes of the runner to stage (at most 1000; fields of `DriveStagedChange`) */
class DriveStageRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    /** @var array<int, array<string, mixed>> */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $changes = [];
}

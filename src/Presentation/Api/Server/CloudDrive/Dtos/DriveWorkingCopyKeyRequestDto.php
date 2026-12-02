<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I1 / I2: a working copy of a space by its key */
class DriveWorkingCopyKeyRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    #[Parameter(in: Parameter::PATH, required: true)]
    public string $workingCopyKey = '';
}

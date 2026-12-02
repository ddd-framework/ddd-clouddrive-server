<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One working copy (I1, I2, I3, I5, I9, I13), with `isPullRequested` */
class DriveWorkingCopyGetResponseDto extends RestResponseDto
{
    /** @var DriveWorkingCopy The working copy */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveWorkingCopy $driveWorkingCopy;
}

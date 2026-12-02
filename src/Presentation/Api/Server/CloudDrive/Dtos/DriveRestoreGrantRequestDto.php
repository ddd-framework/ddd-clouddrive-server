<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I14: the restore read of a blob of the working copy's space */
class DriveRestoreGrantRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public int $driveBlobId = 0;

    #[Parameter(in: Parameter::BODY, required: true)]
    public string $fileName = '';
}

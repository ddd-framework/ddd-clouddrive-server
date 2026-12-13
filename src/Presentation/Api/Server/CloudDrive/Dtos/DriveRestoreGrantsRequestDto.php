<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I14B: the restore reads of several blobs of the working copy's space in one call */
class DriveRestoreGrantsRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    /** @var int[] The blobs, at most {@see \DDD\Presentation\Api\Server\CloudDrive\DriveWorkingCopiesController::MAX_RESTORE_GRANTS} */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveBlobIds = [];
}

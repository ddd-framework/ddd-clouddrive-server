<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyChanges;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I11: what others changed since the cursor (cursor = spaceSeq) */
class DriveWorkingCopyChangesResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveWorkingCopyChanges $changes;
}

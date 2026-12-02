<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K15: a blob of an EXTERNAL space copied into another space (finished by F5) */
class DriveBlobCopyRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public int $targetDriveSpaceId = 0;
}

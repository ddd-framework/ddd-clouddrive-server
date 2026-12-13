<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Content\DriveRestoreGrants;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I14B: one grant per restorable blob; the others are listed as refused */
class DriveRestoreGrantsResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveRestoreGrants $grants;

    /** @var int[] Blobs neither staged in this working copy nor the blob of a version of its space, or not readable */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $refusedDriveBlobIds = [];
}

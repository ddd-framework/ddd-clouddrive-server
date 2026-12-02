<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** D5: versions by id (at most 500) across nodes and spaces */
class DriveVersionsQueryRequestDto extends RequestDto
{
    /** @var int[] */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveFileVersionIds = [];

    /** @var int|null Narrows to one space */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $driveSpaceId = null;
}

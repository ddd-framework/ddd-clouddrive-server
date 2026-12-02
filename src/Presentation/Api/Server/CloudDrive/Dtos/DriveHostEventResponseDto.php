<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventListItem;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C15: the recorded event as the node's history shows it (null when the activity table is missing) */
class DriveHostEventResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveChangeEventListItem $item = null;
}

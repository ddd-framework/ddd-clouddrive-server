<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K7: live or trashed nodes of any spaces to delete for good (at most 200) */
class DriveNodesPurgeRequestDto extends RequestDto
{
    /** @var int[] */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveNodeIds = [];
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyResult;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** What a copy did: counts, one item per node asked for, what was left out */
class DriveNodesCopyResponseDto extends RestResponseDto
{
    /** @var DriveNodeCopyResult The counts, `items` (one per node asked for) and `skippedInside` */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveNodeCopyResult $result;
}

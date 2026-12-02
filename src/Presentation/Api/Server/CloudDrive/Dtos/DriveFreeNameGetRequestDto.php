<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C17: a free name in a folder */
class DriveFreeNameGetRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $folderNodeId;

    #[Parameter(in: Parameter::QUERY, required: true)]
    public string $name = '';
}

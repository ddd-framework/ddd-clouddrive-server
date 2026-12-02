<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I7: the entries of a working copy (all, the current ones, or the one of a path) */
class DriveWorkingCopyEntriesRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $currentOnly = null;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $path = null;
}

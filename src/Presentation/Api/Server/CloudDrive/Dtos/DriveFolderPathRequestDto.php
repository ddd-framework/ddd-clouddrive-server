<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C9: a folder path of the space, found or created with every missing parent (at most 64 deep) */
class DriveFolderPathRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string `a/b/c`, relative to the space's root */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $path = '';
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K3: the scope keys of a space, replaced as a whole */
class DriveSpaceScopeKeysRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string[] */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $scopeKeys = [];
}

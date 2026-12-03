<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** E5: files and folders of a space as one ZIP (folders with everything below them) */
class DriveArchiveCreateRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The selected files and folders (at most `archives.maxSelection`) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveNodeIds = [];

    /** @var string|null The ZIP's name (`.zip` is added); default: the one selected node's name, else the space's title */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $fileName = null;

    /** @var bool|null Also system folders below the selected folders (the listing's rule: always with MANAGE) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $includeSystem = null;
}

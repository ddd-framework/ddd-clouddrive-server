<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** B4 / K5: spaces by ids (at most 5000), keys or kind, with usage */
class DriveSpacesQueryRequestDto extends RequestDto
{
    /** @var int[] */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $driveSpaceIds = [];

    /** @var string[] */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $spaceKeys = [];

    /** @var string[] SYSTEM only: the spaces that carry one of these scope keys (whole key, case and accents ignored, e.g. `agentDrive:location:42`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $scopeKeys = [];

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $spaceKind = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public bool $withUsage = false;
}

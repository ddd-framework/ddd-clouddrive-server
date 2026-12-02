<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K4: limits and title (null leaves a value; 0 = the kind's default) */
class DriveSpaceLimitsRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $quotaBytes = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxFileSizeBytes = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $isAudienceWriteLocked = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $title = null;
}

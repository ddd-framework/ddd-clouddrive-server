<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** B3: the three settings a manager of the space sets; null leaves a setting, 0 = the kind's default */
class DriveSpaceSettingsRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $isAudienceWriteLocked = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $quotaBytes = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxFileSizeBytes = null;
}

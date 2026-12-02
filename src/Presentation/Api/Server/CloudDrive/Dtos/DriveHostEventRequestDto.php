<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C15: an event of the application on a node (its own type, never one of the drive's) */
class DriveHostEventRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveNodeId;

    /** @var string Upper case, digits and `_`, 2 to 64 characters, none of `DRIVE_EVENT_TYPES` */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $eventType = '';

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $detail = null;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvents;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** J1: one page of the feed and the cursor of the next one */
class DriveFeedGetResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveChangeEvents $driveChangeEvents;

    /** @var string|null The cursor after the last event of the page; the request's cursor when the page is empty */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;

    /**
     * @var string The epoch of the drive database (`"<system identifier>.<timeline>.<restore generation>"`): the host keeps it
     * with its cursor and sends it back as `epoch`
     */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $epoch = '';
}

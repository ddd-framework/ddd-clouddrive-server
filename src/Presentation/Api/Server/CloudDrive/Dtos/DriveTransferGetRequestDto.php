<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** H3 / H4: a transfer by its id */
class DriveTransferGetRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveTransferId;
}

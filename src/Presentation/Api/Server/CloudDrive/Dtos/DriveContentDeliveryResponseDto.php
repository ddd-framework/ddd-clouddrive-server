<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** E3 / K13: the service's byte URL (`/drive-content/deliveries?token=…`, relative to the service's base URL) */
class DriveContentDeliveryResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $url = '';

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public ?DateTime $expiresAt = null;
}

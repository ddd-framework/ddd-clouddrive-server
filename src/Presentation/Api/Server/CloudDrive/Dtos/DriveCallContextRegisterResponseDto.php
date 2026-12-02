<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A1: the id to send as `X-Drive-Context-Id`, valid until the JWS's `exp` */
class DriveCallContextRegisterResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $contextId = '';

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public ?DateTime $expiresAt = null;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A1: a call context too large for its header (from 6 KiB of header line) */
class DriveCallContextRegisterRequestDto extends RequestDto
{
    /** @var string The compact JWS; its `cb` names the call that will send the id */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $context = '';
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveUploaders;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C18: the creators, most nodes first; `name` null (the client fills it) */
class DriveUploadersGetResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveUploaders $items;

    /** @var bool More creators than {@see \DDD\Domain\CloudDrive\Services\Server\DriveNodesService::MAX_UPLOADERS} */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isTruncated = false;
}

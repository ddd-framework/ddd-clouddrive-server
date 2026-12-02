<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K8: what was erased */
class DriveSpaceEraseResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $driveSpaceId = 0;

    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $spaceKey = null;

    /** @var int[] */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $driveNodeIds = [];

    /** @var string[] */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $resultLines = [];
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I13: the runner applied the changes up to this `spaceSeq` */
class DriveAcknowledgeRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public int $toCursor = 0;
}

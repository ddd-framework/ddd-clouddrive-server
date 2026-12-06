<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;

/** C4: the client's request with `includeSystem` ({@see DriveIncludeSystemDtoTrait}) */
class DriveListCrossSpaceSearchGetRequestDto extends DriveCrossSpaceSearchGetRequestDto
{
    use DriveIncludeSystemDtoTrait;
}

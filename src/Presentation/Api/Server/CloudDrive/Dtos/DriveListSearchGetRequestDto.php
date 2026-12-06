<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;

/** C3: the client's request with the filters of {@see DriveListFiltersDtoTrait} and `includeSystem` */
class DriveListSearchGetRequestDto extends DriveSearchGetRequestDto
{
    use DriveListFiltersDtoTrait, DriveIncludeSystemDtoTrait;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;

/** C1: the client's request with the filters of {@see DriveListFiltersDtoTrait} */
class DriveListChildrenGetRequestDto extends DriveChildrenGetRequestDto
{
    use DriveListFiltersDtoTrait;
}

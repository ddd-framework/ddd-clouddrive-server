<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFamilyCounts;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C19: the file count per family of a list under its filters except `family` / `families` */
class DriveFamilyCountsGetResponseDto extends RestResponseDto
{
    /** @var DriveFamilyCounts Every family of `DriveFileFamily::FAMILIES` in that order, count 0 included */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveFamilyCounts $items;

    /** @var int Files of the list (the sum of `items`) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $fileCount = 0;

    /** @var int Folders of the list (no family; a family filter leaves them out) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $folderCount = 0;
}

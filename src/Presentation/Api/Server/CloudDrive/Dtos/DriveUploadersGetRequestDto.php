<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C18: who created the live nodes of a space, of a folder or (with `recursive`) of a folder and everything below it */
class DriveUploadersGetRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The folder; omitted = the whole space */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $folderNodeId = null;

    /** @var bool|null With a folder: everything below it, not only its children */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $recursive = null;

    /** @var bool|null Also system folders (`work/`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * G6: copies files and folders of a space into a folder of the same or another space (folders with their subtree;
 * read right on the source, write right on the target)
 */
class DriveNodesCopyRequestDto extends RequestDto
{
    /** @var int The space the nodes lie in (the source) */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The files and folders (at most 500) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveNodeIds = [];

    /** @var int|null The target space; omitted = the source space */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetDriveSpaceId = null;

    /** @var int|null The target folder; omitted = the target space's root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetFolderNodeId = null;

    /**
     * @var string|null The name of a copy whose name is taken in the target folder, `%name%` = the name without its
     * extension (the extension stays); default `%name% (copy)`. The host sets it in the person's language
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $copyNameTemplate = null;

    /** @var string|null The same when that name is taken too, with `%number%` (2, 3 …); default `%name% (copy %number%)` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $copyNameTemplateNumbered = null;
}

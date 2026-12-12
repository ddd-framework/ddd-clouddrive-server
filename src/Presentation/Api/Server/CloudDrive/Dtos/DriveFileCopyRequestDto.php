<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** F7: a server copy Drive → Drive into the path's space (the target) */
class DriveFileCopyRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public int $sourceDriveNodeId = 0;

    /** @var int|null Default: the source's current released version */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $sourceDriveFileVersionId = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetFolderNodeId = null;

    /** @var string|null Created when missing (instead of `targetFolderNodeId`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $targetFolderPath = null;

    /** @var string|null Default: the source's name */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $name = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $comment = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $expectedLatestVersionId = null;

    /** @var array<string, mixed>|null {@see \DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields}; `copiedFrom*` is set from the source */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $fileWrite = null;

    /**
     * @var int|null Above 0: the scan runs inside the call; multi-tenant the call waits for its scan job, at most 10 s,
     * and shows the state reached
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $scanWaitSeconds = null;
}

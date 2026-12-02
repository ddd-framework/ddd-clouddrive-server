<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** D4: the released bytes of a file's current or named version, at most `maxBytes` */
class DriveNodeBytesGetRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveNodeId;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $versionId = null;

    /** @var int|null Default and ceiling `CloudDrive.Server.settings.maxBytesRead` (16 MiB) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $maxBytes = null;

    /** @var bool|null Records READ_BY_AGENT */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $recordsAgentRead = null;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I11 / I12: changes after a `spaceSeq` (I11) or of the working copy itself (I12) */
class DriveWorkingCopyChangesRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $after = null;

    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var string|null I12: comma-separated event types */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $eventTypes = null;
}

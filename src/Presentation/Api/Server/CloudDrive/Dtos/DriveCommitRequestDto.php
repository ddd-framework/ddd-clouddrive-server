<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** I10: commits staged entries (all, or `paths`), with resolutions of conflicts */
class DriveCommitRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveWorkingCopyId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public string $message = '';

    /** @var string[]|null */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $paths = null;

    /** @var array<int, array{path: string, resolution: string, bothName?: string}>|null */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $resolutions = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $conversationKey = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $origin = null;
}

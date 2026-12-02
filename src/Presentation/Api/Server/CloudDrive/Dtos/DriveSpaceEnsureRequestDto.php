<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K1: find or create a space by its key (the values apply to a new space only) */
class DriveSpaceEnsureRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public string $spaceKey = '';

    #[Parameter(in: Parameter::BODY, required: false)]
    public string $spaceKind = 'default';

    #[Parameter(in: Parameter::BODY, required: false)]
    public string $audience = 'INTERNAL';

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $title = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $ownerPrincipalKey = null;

    /** @var string[] */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $scopeKeys = [];

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $quotaBytes = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxFileSizeBytes = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $isAudienceWriteLocked = null;
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionCandidates;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K19: one page of pictures to caption, and whether captions are taken here */
class DriveCaptionCandidatesGetResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $captionsEnabled = false;

    /** @var string|null Why captions are not taken here (tenant switch, previews off, table missing); null when they are */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $captionsOffReason = null;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveCaptionCandidates $candidates;

    /** @var int|null `afterNodeId` of the next page; null when this page is the last */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $nextAfterNodeId = null;
}

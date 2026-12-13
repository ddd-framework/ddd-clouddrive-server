<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K20: a picture's machine caption from the host's vision model (foreign text: cleaned and capped by the service) */
class DriveCaptionPutRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveNodeId;

    /** @var int The blob the caption was made from (K19's `driveBlobId`) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public int $driveBlobId = 0;

    /** @var string The caption (at most 1000 characters are kept) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $text = '';

    /** @var string[] English keywords (at most 24 of 48 characters) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $keywords = [];

    /** @var string|null Text visible in the picture */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $visibleText = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public bool $containsText = false;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $languageCode = null;

    /** @var string|null The model, as the host names it (`OPENAI.GPT6_LUNA`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $model = null;

    /** @var string|null TILE or PREVIEW */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $inputKind = null;
}

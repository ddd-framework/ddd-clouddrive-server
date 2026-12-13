<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K19: pictures the host may caption */
class DriveCaptionCandidatesGetRequestDto extends RequestDto
{
    /** @var int|null At most `contentIndex.captions.maxCandidatesPerPage` (default 200) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var int|null The last node id of the previous page: the page starts after it */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $afterNodeId = null;

    /** @var string|null Only these files: node ids, comma separated (at most 500) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $nodeIds = null;

    /** @var bool|null Also pictures that have a caption (with it): a re-run with another model or input */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeCaptioned = null;
}

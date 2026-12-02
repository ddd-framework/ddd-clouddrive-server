<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K14: the PDF rendition of a blob (an Office file of an EXTERNAL space) */
class DriveBlobRenditionRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::BODY, required: true)]
    public string $fileName = '';
}

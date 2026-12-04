<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\Attributes\RawRequestBody;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** F4: one part of a multipart upload (the blob comes from the upload token); the body is the part's bytes, never JSON */
#[RawRequestBody]
class DriveUploadPartBytesRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $partNumber;
}

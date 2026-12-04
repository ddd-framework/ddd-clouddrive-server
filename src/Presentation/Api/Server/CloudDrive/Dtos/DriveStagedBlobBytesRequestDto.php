<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\Attributes\RawRequestBody;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * I16/I17: the bytes of a staged blob or of one of its parts (the working-copy token comes in `X-Drive-Token`). The
 * body is the file's content and is never read as JSON, whatever `Content-Type` the client sends: a file holding a
 * JSON object cannot set `driveBlobId` or `partNumber`.
 */
#[RawRequestBody]
class DriveStagedBlobBytesRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::PATH, required: false)]
    public ?int $partNumber = null;
}

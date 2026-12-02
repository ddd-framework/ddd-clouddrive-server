<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadBytesResponseDto as ClientDriveUploadBytesResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** F3 / F4 / I16 / I17: what arrived, with the part's `etag` (pending client change) */
class DriveUploadBytesResponseDto extends ClientDriveUploadBytesResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $etag = null;
}

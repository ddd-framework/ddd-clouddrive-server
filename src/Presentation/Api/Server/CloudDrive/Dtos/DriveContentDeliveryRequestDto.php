<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** E3: the host's fetch of a file's bytes, under the checks of E1 */
class DriveContentDeliveryRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::BODY, required: true)]
    public int $driveNodeId = 0;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $versionId = null;

    /** @var string|null DOWNLOAD (default), INLINE, THUMBNAIL or RENDITION */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $purpose = null;
}

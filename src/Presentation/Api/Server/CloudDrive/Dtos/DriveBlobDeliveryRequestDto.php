<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K13: a delivery of a blob of an EXTERNAL space the host checked at the provider */
class DriveBlobDeliveryRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $purpose = null;

    #[Parameter(in: Parameter::BODY, required: true)]
    public string $fileName = '';

    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $contentType = null;

    #[Parameter(in: Parameter::BODY, required: false)]
    public bool $isOfficeRendition = false;
}

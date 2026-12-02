<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K6: nodes over all spaces whose expiry is before a moment, oldest first */
class DriveNodesSystemQueryRequestDto extends RequestDto
{
    /** @var string ISO 8601 */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $expiresBefore = '';

    /** @var int|null At most 1000 */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $limit = null;
}

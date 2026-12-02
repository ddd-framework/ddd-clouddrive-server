<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** J1: the feed over every space after a cursor */
class DriveFeedGetRequestDto extends RequestDto
{
    /** @var string|null `"<txid>:<id>"` of the previous page; absent = from the start */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $after = null;

    /**
     * @var string|null The epoch the host's cursor belongs to (`epoch` of the page it came from); another one answers
     * 409 `CURSOR_FROM_OTHER_EPOCH`
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $epoch = null;

    /** @var int|null At most 5000 */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;
}

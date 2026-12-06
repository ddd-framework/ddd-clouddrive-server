<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * `includeSystem` of the searches C3 and C4 (pending client change: the client's `DriveSearchGetRequestDto` and
 * `DriveCrossSpaceSearchGetRequestDto` carry it from its next release on). The rule of the lists (docs/api.md 4.8):
 * true shows system nodes, false hides them for every caller, not given shows them only where the caller has MANAGE.
 */
trait DriveIncludeSystemDtoTrait
{
    /** @var bool|null true: system nodes (`work/`, `.agent/`) too; false: never; not given: only in spaces the caller manages */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;
}

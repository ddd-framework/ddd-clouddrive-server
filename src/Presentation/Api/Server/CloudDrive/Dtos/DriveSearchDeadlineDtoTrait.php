<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * `deadlineMilliseconds` of the searches C3 and C4 (3.16.1): the time the caller still waits for the answer. The
 * search ranks and names its hits in full, then reads passages only while time is left (a hit without its passage
 * carries `passageOmittedReason` BUDGET, never dropped) and leaves out the spelling run, place counts, facets, further
 * matches and matched sentences past it (`skippedStages`). Clamped to 500 .. 120000; not given: the service's own budgets.
 */
trait DriveSearchDeadlineDtoTrait
{
    /** @var int|null Milliseconds the caller still waits for this answer (500 to 120000); not given: no deadline */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $deadlineMilliseconds = null;
}

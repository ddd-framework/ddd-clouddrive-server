<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Why an action leaves a node as it is: the code a screen translates ({@see DriveNodeBulkSkipWithCode} REASON_*) and
 * the readable reason
 */
class DriveNodeSkipReason extends ValueObject
{
    /** @var string One of the REASON_* codes of {@see DriveNodeBulkSkipWithCode} */
    public string $reasonCode = '';

    public string $reason = '';

    public static function create(string $reasonCode, string $reason): static
    {
        $driveNodeSkipReason = new static();
        $driveNodeSkipReason->reasonCode = $reasonCode;
        $driveNodeSkipReason->reason = $reason;
        return $driveNodeSkipReason;
    }
}

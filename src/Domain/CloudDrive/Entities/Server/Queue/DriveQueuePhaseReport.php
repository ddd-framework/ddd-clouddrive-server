<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;

/**
 * One phase a supervised consumer reported to its supervisor (`app:drive:queue:supervise`): a line
 * `<phase> <queue> <leaseId|-> <deadline unix seconds>` of the phase pipe.
 */
class DriveQueuePhaseReport extends ValueObject
{
    /** @var string One of {@see DriveQueueConsumerService::PHASES} */
    public string $phase = DriveQueueConsumerService::PHASE_FETCH;

    public ?string $queueName = null;

    public ?string $leaseId = null;

    /** Unix seconds after which the supervisor kills the child */
    public int $deadline = 0;

    public static function create(string $phase, ?string $queueName, ?string $leaseId, int $deadline): static
    {
        $driveQueuePhaseReport = new static();
        $driveQueuePhaseReport->phase = $phase;
        $driveQueuePhaseReport->queueName = $queueName;
        $driveQueuePhaseReport->leaseId = $leaseId;
        $driveQueuePhaseReport->deadline = $deadline;
        return $driveQueuePhaseReport;
    }

    /** The report of one pipe line; null for a line that is not one */
    public static function fromLine(string $phaseLine): ?static
    {
        $parts = explode(' ', trim($phaseLine));
        if (count($parts) !== 4 || !in_array($parts[0], DriveQueueConsumerService::PHASES, true) || !ctype_digit($parts[3])) {
            return null;
        }
        return static::create(
            $parts[0],
            preg_match('/^[a-z0-9_]{1,64}$/', $parts[1]) === 1 ? $parts[1] : null,
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $parts[2]) === 1 ? $parts[2] : null,
            (int)$parts[3]
        );
    }

    public function toLine(): string
    {
        return sprintf("%s %s %s %d\n", $this->phase, $this->queueName ?? '-', $this->leaseId ?? '-', $this->deadline);
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

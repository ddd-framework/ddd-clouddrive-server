<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;

/**
 * A terminal event of a supervised consumer (docs/operations.md › Job queue › Supervisor): the supervisor killed its
 * child at a phase deadline. Written first to the consumer's control event file (a local file, no database), then
 * applied to the control store by the control agent and, before it counts its predecessor's deaths, by the next child:
 * a kill in ACK closes its lease ACK_KILLED (no death). Applying is idempotent (`eventUuid`).
 */
class DriveQueueControlEvent extends ValueObject
{
    public string $eventUuid = '';

    public string $consumerId = '';

    public string $queueName = '';

    /** @var string One of {@see DriveQueueConsumerService::PHASES} */
    public string $phase = DriveQueueConsumerService::PHASE_FETCH;

    public ?string $leaseId = null;

    /** Unix seconds of the kill */
    public int $occurredAt = 0;

    /**
     * The killed child spent the platform's time (the control store) for the named lease or admission: the kill counts
     * for no tenant's breaker (an ACK kill still is no death of the job). Absent in an older line: the tenant's time.
     */
    public bool $isPlatformTime = false;

    public static function createKill(string $consumerId, string $queueName, string $phase, ?string $leaseId, bool $isPlatformTime = false): static
    {
        $driveQueueControlEvent = new static();
        $driveQueueControlEvent->eventUuid = DriveMessageIdentityStamp::generateUuid();
        $driveQueueControlEvent->consumerId = $consumerId;
        $driveQueueControlEvent->queueName = $queueName;
        $driveQueueControlEvent->phase = $phase;
        $driveQueueControlEvent->leaseId = $leaseId;
        $driveQueueControlEvent->occurredAt = time();
        $driveQueueControlEvent->isPlatformTime = $isPlatformTime;
        return $driveQueueControlEvent;
    }

    /** Whether the killed child had finished its handler (a kill in ACK: no death of the job) */
    public function isAckKill(): bool
    {
        return $this->phase === DriveQueueConsumerService::PHASE_ACK && $this->leaseId !== null;
    }

    /** One line of the control event file (JSON) */
    public function toLine(): string
    {
        return json_encode([
            'eventUuid' => $this->eventUuid,
            'consumerId' => $this->consumerId,
            'queueName' => $this->queueName,
            'phase' => $this->phase,
            'leaseId' => $this->leaseId,
            'occurredAt' => $this->occurredAt,
            'isPlatformTime' => $this->isPlatformTime,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** The event of one line; null for a line that is not one */
    public static function fromLine(string $line): ?static
    {
        $values = json_decode(trim($line), true, 2);
        if (!is_array($values) || !DriveMessageIdentityStamp::isUuid($values['eventUuid'] ?? null)
            || !is_string($values['consumerId'] ?? null) || preg_match('/^[A-Za-z0-9_.:\-]{1,200}$/', $values['consumerId']) !== 1
            || !is_string($values['queueName'] ?? null) || preg_match('/^[a-z0-9_]{1,64}$/', $values['queueName']) !== 1
            || !in_array($values['phase'] ?? null, DriveQueueConsumerService::PHASES, true)
            || !is_int($values['occurredAt'] ?? null)
            || (($values['leaseId'] ?? null) !== null && !DriveMessageIdentityStamp::isUuid($values['leaseId']))
            || !is_bool($values['isPlatformTime'] ?? false)) {
            return null;
        }
        $driveQueueControlEvent = new static();
        $driveQueueControlEvent->eventUuid = $values['eventUuid'];
        $driveQueueControlEvent->consumerId = $values['consumerId'];
        $driveQueueControlEvent->queueName = $values['queueName'];
        $driveQueueControlEvent->phase = $values['phase'];
        $driveQueueControlEvent->leaseId = $values['leaseId'] ?? null;
        $driveQueueControlEvent->occurredAt = $values['occurredAt'];
        $driveQueueControlEvent->isPlatformTime = $values['isPlatformTime'] ?? false;
        return $driveQueueControlEvent;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->eventUuid);
    }
}

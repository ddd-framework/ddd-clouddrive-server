<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One admission of a consumer to a queue, held in the control store (docs/operations.md › Job queue): claimed before
 * the fetch, carries the fetched row's uuid and origin once a row is decoded, closed by ack, reject, release (no row)
 * or a death. A live lease with a message whose consumer died is a death of that message's job; a lease without a
 * message never is.
 */
class DriveQueueLease extends ValueObject
{
    /** The tenant of a single-tenant deployment (1.1.0 has no other) */
    public const string DEFAULT_TENANT_ID = 'default';

    public const string OUTCOME_ACKED = 'ACKED';

    public const string OUTCOME_REJECTED = 'REJECTED';

    /** No row, or the row went elsewhere (refused, already admitted under another lease) */
    public const string OUTCOME_RELEASED = 'RELEASED';

    /** The supervisor killed the child in its ack phase: no death, the row comes back after redeliver_timeout */
    public const string OUTCOME_ACK_KILLED = 'ACK_KILLED';

    /** The consumer died while it held the message: a death of the job */
    public const string OUTCOME_DIED = 'DIED';

    /** The consumer died before a message was attached: no death of any job */
    public const string OUTCOME_ABANDONED = 'ABANDONED';

    public string $leaseId;

    public string $consumerId;

    public string $tenantId = self::DEFAULT_TENANT_ID;

    public string $queueName;

    public ?string $messageId = null;

    public ?string $messageUuid = null;

    public ?string $originUuid = null;

    public int $admittedAt = 0;

    public int $deadline = 0;

    public static function create(string $leaseId, string $consumerId, string $queueName, int $admittedAt, int $deadline): static
    {
        $driveQueueLease = new static();
        $driveQueueLease->leaseId = $leaseId;
        $driveQueueLease->consumerId = $consumerId;
        $driveQueueLease->queueName = $queueName;
        $driveQueueLease->admittedAt = $admittedAt;
        $driveQueueLease->deadline = $deadline;
        return $driveQueueLease;
    }

    public function hasMessage(): bool
    {
        return $this->messageUuid !== null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->leaseId);
    }
}

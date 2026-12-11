<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One admission of a consumer to a queue (docs/operations.md › Job queue): claimed in memory before the fetch, written
 * to the control store only when a fetched row is attached (with its uuid and origin), closed by ack, reject, release
 * (the row went elsewhere) or a death. A live lease with a message whose consumer died is a death of that message's
 * job. A lease without a message is never written from 2.0.1 (2.0.0 wrote one per poll, closed RELEASED or
 * ABANDONED; the maintenance deletes those).
 */
class DriveQueueLease extends ValueObject
{
    /** The tenant of a single-tenant deployment (2.0.0 has no other) */
    public const string DEFAULT_TENANT_ID = 'default';

    public const string OUTCOME_ACKED = 'ACKED';

    public const string OUTCOME_REJECTED = 'REJECTED';

    /** The attached row went elsewhere (past the delivery limit); 2.0.0 also closed every empty poll's lease so */
    public const string OUTCOME_RELEASED = 'RELEASED';

    /** The supervisor killed the child in its ack phase: no death, the row comes back after redeliver_timeout */
    public const string OUTCOME_ACK_KILLED = 'ACK_KILLED';

    /** The consumer died while it held the message: a death of the job */
    public const string OUTCOME_DIED = 'DIED';

    /** The consumer ended before the ack on a leave check, or (2.0.0 leases) died before a message was attached: no death of any job */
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

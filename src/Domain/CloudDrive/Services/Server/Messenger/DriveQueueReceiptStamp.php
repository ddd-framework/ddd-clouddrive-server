<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Added by the drive transport to every row it hands to the worker, never sent (the codec writes allowlisted stamps
 * only): the queue the row came from, its row id and the control-store lease that admitted it. Ack, reject and the
 * retry's lease bookkeeping go by it; a consumed drive message without it is an isolation failure
 * ({@see DriveQueueWorkerSubscriber}).
 */
#[Exclude]
class DriveQueueReceiptStamp implements NonSendableStampInterface
{
    public function __construct(
        public readonly string $queueName,
        public readonly string $messageId,
        public readonly ?string $leaseId,
        public readonly string $messageUuid,
        public readonly string $originUuid,
        /** Multi-tenant: the tenant whose database the row came from (ack and reject only under that tenant) */
        public readonly ?string $tenantId = null,
    ) {
    }
}

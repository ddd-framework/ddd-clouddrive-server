<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * How often the queue row of a received job has been handed to a worker, this delivery included
 * ({@see DriveDoctrineConnection::DELIVERY_COUNT_HEADER}). Never sent: a retry is a new row with its own count.
 */
#[Exclude]
class DriveDeliveryCountStamp implements NonSendableStampInterface
{
    public function __construct(public readonly int $deliveryCount)
    {
    }
}

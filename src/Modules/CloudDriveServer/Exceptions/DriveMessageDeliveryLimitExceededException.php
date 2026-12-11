<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * A job of the service's queue was handed to a worker more often than `jobs.maxDeliveries` allows without being
 * acknowledged: its handler took the worker down each time (out of memory, a segfault, a kill), which Messenger never
 * counts as a failure. The job goes to `drive_failed` instead of being handed out again
 * (docs/operations.md › Poison messages).
 */
class DriveMessageDeliveryLimitExceededException extends InternalErrorException
{
    public ?string $messageClass = null;

    public ?string $queueName = null;

    public int $deliveryCount = 0;

    public static function forMessage(?string $messageClass, string $queueName, string $messageId, int $deliveryCount, int $maxDeliveries): static
    {
        $driveMessageDeliveryLimitExceededException = new static(sprintf(
            'The job %s (%s) of the queue %s was delivered %d times without an acknowledgement (at most %d): its handler ended the worker each time; it was moved to the failed queue',
            $messageId,
            $messageClass ?? 'unknown message class',
            $queueName,
            $deliveryCount,
            $maxDeliveries
        ));
        $driveMessageDeliveryLimitExceededException->messageClass = $messageClass;
        $driveMessageDeliveryLimitExceededException->queueName = $queueName;
        $driveMessageDeliveryLimitExceededException->deliveryCount = $deliveryCount;
        return $driveMessageDeliveryLimitExceededException;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

/**
 * The lease a running drive job holds is no longer the live one of its message (docs/operations.md › Job queue › Lease
 * fencing): another consumer took the row over after the deadline (the lease was closed DIED), the reaper closed it, or
 * the consumer closed it itself. The job's further writes, its follow-up sends, its retry and its ack are refused: the
 * live holder runs the job, never two handlers of one uuid at once with both completing.
 */
class DriveQueueLeaseLostException extends DriveQueueControlException
{
    public static function forLease(string $leaseId, string $operation): static
    {
        return new static('The lease ' . $leaseId . ' of this drive job is no longer live (taken over or closed): ' . $operation . ' is refused');
    }
}

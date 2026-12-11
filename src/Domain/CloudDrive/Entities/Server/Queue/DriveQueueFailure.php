<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;

/**
 * A failed drive job as the control store knows it (`failures`, keyed by the uuid of the row in `drive_failed`):
 * written by the consumer that moved the row there, the only proof a row may be retried
 * (`app:drive:queue:retry-failed`). The row's own `X-Drive-Refusal` header is not under the MAC and is never read for
 * this.
 */
class DriveQueueFailure extends ValueObject
{
    public string $failedUuid = '';

    public string $originUuid = '';

    /** The queue the job goes back to */
    public string $queueName = '';

    /** HANDLER_FAILED, DELIVERY_LIMIT or a refusal reason (REPEATED_WORKER_DEATH) */
    public string $reason = '';

    /** @var string {@see DriveControlStoreService::RETRY_SCOPE_ANY} or {@see DriveControlStoreService::RETRY_SCOPE_BY_ID} */
    public string $retryScope = DriveControlStoreService::RETRY_SCOPE_ANY;

    public static function create(string $failedUuid, string $originUuid, string $queueName, string $reason, string $retryScope): static
    {
        $driveQueueFailure = new static();
        $driveQueueFailure->failedUuid = $failedUuid;
        $driveQueueFailure->originUuid = $originUuid;
        $driveQueueFailure->queueName = $queueName;
        $driveQueueFailure->reason = $reason;
        $driveQueueFailure->retryScope = $retryScope;
        return $driveQueueFailure;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->failedUuid);
    }
}

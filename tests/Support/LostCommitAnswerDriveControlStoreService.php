<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use RuntimeException;

/** The control store whose attach commits and then fails as if its commit answer was lost (while `$isLosingCommitAnswers`) */
class LostCommitAnswerDriveControlStoreService extends DriveControlStoreService
{
    public bool $isLosingCommitAnswers = true;

    public function attachMessageToLease(DriveQueueLease $driveQueueLease, string $messageId, string $messageUuid, string $originUuid, int $handleDeadlineSeconds, bool $mayReapExpiredLease = true, ?string $admissionId = null): string
    {
        $attachResult = parent::attachMessageToLease($driveQueueLease, $messageId, $messageUuid, $originUuid, $handleDeadlineSeconds, $mayReapExpiredLease, $admissionId);
        if ($this->isLosingCommitAnswers) {
            // the lease is written, the caller never hears it
            $driveQueueLease->messageId = $driveQueueLease->messageUuid = $driveQueueLease->originUuid = null;
            throw new RuntimeException('SSL connection has been closed unexpectedly (the commit answer was lost)');
        }
        return $attachResult;
    }
}

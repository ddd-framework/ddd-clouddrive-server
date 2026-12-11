<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Symfony\Commands\CloudDrive\DriveQueueRetryFailed;
use RuntimeException;

/**
 * The retry command interrupted at its move: before it (the process ended after the authorization was used) or after
 * its commit (the commit's answer was lost).
 */
class InterruptedDriveQueueRetryFailed extends DriveQueueRetryFailed
{
    public const string INTERRUPT_BEFORE_MOVE = 'beforeMove';

    public const string INTERRUPT_AFTER_COMMIT = 'afterCommit';

    public function __construct(protected string $interruptAt)
    {
        parent::__construct();
    }

    protected function moveRowToQueue(DriveDoctrineConnection $failedConnection, string $messageId, array $encodedEnvelope, string $targetQueueName): void
    {
        if ($this->interruptAt === self::INTERRUPT_AFTER_COMMIT) {
            parent::moveRowToQueue($failedConnection, $messageId, $encodedEnvelope, $targetQueueName);
        }
        throw new RuntimeException('interrupted ' . $this->interruptAt);
    }
}

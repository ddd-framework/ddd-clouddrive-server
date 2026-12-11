<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueWorkerSubscriber;

/** The worker subscriber that records the exit code instead of ending the test process */
class RecordingDriveQueueWorkerSubscriber extends DriveQueueWorkerSubscriber
{
    public ?int $recordedExitCode = null;

    protected function terminateConsumer(int $exitCode): void
    {
        $this->recordedExitCode = $exitCode;
    }
}

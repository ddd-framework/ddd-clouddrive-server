<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;

/** The consumer service writing its phase pipe into memory (the lines a supervisor would read) */
class MemoryPhaseStreamDriveQueueConsumerService extends DriveQueueConsumerService
{
    /** @var resource|null */
    public mixed $memoryStream = null;

    public function readWrittenLines(): string
    {
        rewind($this->memoryStream);
        return (string)stream_get_contents($this->memoryStream);
    }

    protected function getPhaseStream(): mixed
    {
        return $this->memoryStream ??= fopen('php://memory', 'w+');
    }
}

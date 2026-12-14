<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The self-healing of a unit test on a scripted search service, its log recorded */
#[Exclude]
class ProvisionTestDriveIndexHealingService extends DriveIndexHealingService
{
    public RecordingLogger $recordingLogger;

    public function __construct(public ProvisionRecordingDriveContentIndexService $provisionRecordingDriveContentIndexService)
    {
        $this->recordingLogger = new RecordingLogger();
    }

    protected function getLogger(): LoggerInterface
    {
        return $this->recordingLogger;
    }

    protected function getDriveContentIndexService(): DriveContentIndexService
    {
        return $this->provisionRecordingDriveContentIndexService;
    }
}

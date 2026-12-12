<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Merges\DriveCommandOutput;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;

/**
 * The merge service around a given pod scratch room, git replaced by a recorder (it answers a clean merge of "merged")
 * that notes whether this process held a scratch reservation while it ran.
 */
class ScratchTestDriveTextMergeService extends DriveTextMergeService
{
    /** @var bool[] Per run: whether the reservation file of this process existed */
    public array $reservationHeldByRun = [];

    public function __construct(
        public ScratchTestDriveBlobsService $scratchTestDriveBlobsService,
        public string $reservationsDirectory,
        public ?DriveTenantContextService $testDriveTenantContextService = null
    ) {
    }

    protected function getDriveTenantContextService(): DriveTenantContextService
    {
        return $this->testDriveTenantContextService ?? parent::getDriveTenantContextService();
    }

    protected function runMergeCommand(string $workingDirectory, ?DriveOfficeRenditionSettings $driveOfficeRenditionSettings = null): DriveCommandOutput
    {
        $this->reservationHeldByRun[] = is_file($this->reservationsDirectory . '/' . getmypid());
        $driveCommandOutput = new DriveCommandOutput();
        $driveCommandOutput->standardOutput = 'merged';
        $driveCommandOutput->exitCode = 0;
        return $driveCommandOutput;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        return $this->scratchTestDriveBlobsService;
    }
}

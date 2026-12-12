<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;

/**
 * The rendition service around a given store, pod scratch room and settings, its converter replaced by a recorder that
 * fails the conversion: the paths around the scratch reservation and the bounded download are reachable from a test.
 */
class ScratchTestDriveOfficeRenditionsService extends DriveOfficeRenditionsService
{
    /** @var string[] The working directories the converter was started in */
    public array $convertedWorkingDirectories = [];

    public function __construct(public ScratchTestDriveBlobsService $scratchTestDriveBlobsService, public DriveOfficeRenditionSettings $testSettings)
    {
    }

    public function getSettings(): DriveOfficeRenditionSettings
    {
        return clone $this->testSettings;
    }

    public function downloadSourceForTest(ObjectStorage $objectStorage, string $storageKey, string $workingDirectory, string $extension, int $recordedBytes): string
    {
        return $this->downloadSource($objectStorage, $storageKey, $workingDirectory, $extension, $this->testSettings, $recordedBytes);
    }

    protected function convertToPdf(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, string $sourceFilePath, string $extension): string
    {
        $this->convertedWorkingDirectories[] = $workingDirectory;
        throw DriveOfficeRenditionFailedException::forReason(self::FAILURE_CONVERSION, 'the test converter fails');
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        return $this->scratchTestDriveBlobsService;
    }
}

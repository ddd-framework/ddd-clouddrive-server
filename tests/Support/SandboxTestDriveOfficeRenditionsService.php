<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;

/**
 * The rendition service with its conversion step reachable from a test (tests/Sandbox): the profile and the converter
 * run exactly as in a render job, without a blob or a store.
 */
class SandboxTestDriveOfficeRenditionsService extends DriveOfficeRenditionsService
{
    /**
     * @return string the PDF's path on the host
     */
    public function convertDocumentToPdf(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, string $sourceFilePath, string $extension): string
    {
        $this->writeProfile($workingDirectory);
        return $this->convertToPdf($driveOfficeRenditionSettings, $workingDirectory, $sourceFilePath, $extension);
    }
}

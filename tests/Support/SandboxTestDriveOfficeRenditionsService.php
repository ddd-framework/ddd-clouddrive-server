<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterSandboxRequest;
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

    /**
     * The same job as a render (profile, arguments, sandbox), its export filter replaced by plain text (a spreadsheet:
     * CSV): what the converter made of the document, readable by a test (the image has no PDF text extractor).
     *
     * @return string the document's text as the converter exported it
     */
    public function convertDocumentToText(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, string $sourceFilePath, string $extension): string
    {
        $this->writeProfile($workingDirectory);
        $arguments = static::buildConvertArguments($driveOfficeRenditionSettings, $workingDirectory, $sourceFilePath, $extension, DriveConverterSandboxRequest::SANDBOX_PROFILE_DIRECTORY, DriveConverterSandboxRequest::SANDBOX_OUTPUT_DIRECTORY);
        $textExtension = in_array($extension, ['ods', 'xlsx'], true) ? 'csv' : 'txt';
        $arguments[(int)array_search('--convert-to', $arguments, true) + 1] = $textExtension === 'csv' ? 'csv' : 'txt:Text (encoded):UTF8';
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $driveConverterRun = $driveConverterIsolationService->runConverter(
            $driveOfficeRenditionSettings,
            $workingDirectory,
            $driveOfficeRenditionSettings->binary,
            $arguments,
            null,
            true,
            true,
            DriveConverterSandboxRequest::create(
                $driveConverterIsolationService->findSandboxScratchBytes($driveOfficeRenditionSettings),
                1024 * 1024,
                static::buildProfileDirectory($workingDirectory),
                DriveConverterSandboxRequest::SANDBOX_OUTPUT_DIRECTORY . '/' . pathinfo($sourceFilePath, PATHINFO_FILENAME) . '.' . $textExtension
            )
        );
        if ($driveConverterRun->exitCode !== 0) {
            throw new \RuntimeException('the text export failed: ' . $driveConverterRun->output);
        }
        return (string)file_get_contents((string)$driveConverterRun->standardOutputFilePath);
    }
}

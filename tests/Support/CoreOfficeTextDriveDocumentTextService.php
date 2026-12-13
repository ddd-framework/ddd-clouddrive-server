<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\Services\DocumentTextExtractionService;

/** The Office text path with a filesystem blob store and Core's extraction service given by the test (no container) */
class CoreOfficeTextDriveDocumentTextService extends DriveDocumentTextService
{
    public function __construct(
        public FilesystemDriveBlobsService $filesystemDriveBlobsService,
        public DocumentTextExtractionService $documentTextExtractionService
    ) {
    }

    public function extractOfficeTextForTest(DriveBlob $driveBlob, string $fileName): DriveDocumentText
    {
        return $this->extractOfficeText($driveBlob, $fileName);
    }

    public function buildCoreDocumentTextExtractionSettingsForTest(): object
    {
        return $this->buildCoreDocumentTextExtractionSettings($this->documentTextExtractionService);
    }

    protected function getCoreDocumentTextExtractionService(): object
    {
        return $this->documentTextExtractionService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        return $this->filesystemDriveBlobsService;
    }
}

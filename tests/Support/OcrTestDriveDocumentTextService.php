<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveOcrService;

/** The PDF text path of a working directory with OCR by the given service (no container, no sandbox) */
class OcrTestDriveDocumentTextService extends DriveDocumentTextService
{
    public function __construct(public DriveOcrService $driveOcrService)
    {
    }

    public function readPdfTextWithOcrForTest(string $workingDirectory, DriveContentIndexSettings $driveContentIndexSettings, bool $isMultiTenantMode = false): DriveDocumentText
    {
        $driveDocumentText = $this->readPdfTextOfWorkingDirectory($workingDirectory, $driveContentIndexSettings, $isMultiTenantMode);
        return $this->addOcrTextOfPagesWithoutTextLayer($driveDocumentText, $workingDirectory, $driveContentIndexSettings, $isMultiTenantMode);
    }

    protected function getDriveOcrService(): DriveOcrService
    {
        return $this->driveOcrService;
    }
}

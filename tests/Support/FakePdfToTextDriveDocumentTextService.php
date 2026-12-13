<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;

/** The PDF text path with a fake `pdftotext` script given by the test (no container, no sandbox) */
class FakePdfToTextDriveDocumentTextService extends DriveDocumentTextService
{
    public function __construct(public string $fakePdfToTextBinary)
    {
    }

    public function readPdfTextOfWorkingDirectoryForTest(string $workingDirectory, DriveContentIndexSettings $driveContentIndexSettings): DriveDocumentText
    {
        return $this->readPdfTextOfWorkingDirectory($workingDirectory, $driveContentIndexSettings, false);
    }

    protected function getPdfToTextBinary(): string
    {
        return $this->fakePdfToTextBinary;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveOcrService;

/** OCR with the page renderer and tesseract given by the test (fake scripts or the real binaries) */
class FakeToolsDriveOcrService extends DriveOcrService
{
    public function __construct(public string $pageRenderBinary = self::PAGE_RENDER_BINARY, public string $ocrBinary = self::OCR_BINARY)
    {
    }

    protected function getPageRenderBinary(): string
    {
        return $this->pageRenderBinary;
    }

    protected function getOcrBinary(): string
    {
        return $this->ocrBinary;
    }
}

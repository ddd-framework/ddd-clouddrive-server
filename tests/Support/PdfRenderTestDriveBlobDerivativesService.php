<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Imagick;
use Symfony\Component\Process\Process;

/**
 * The PDF steps of {@see DriveBlobDerivativesService} callable from a unit test: the render and the decode of its PNG,
 * optionally with a process that outlives the timeout (`sleep`) in place of pdftoppm
 */
class PdfRenderTestDriveBlobDerivativesService extends DriveBlobDerivativesService
{
    public bool $isRenderReplacedBySleep = false;

    public int $renderTimeoutSeconds = 30;

    public function renderFirstPdfPageForTest(string $workingDirectory): string
    {
        return $this->renderFirstPdfPage($workingDirectory, false);
    }

    public function decodeRenderedPdfPageForTest(string $pagePngPath): Imagick
    {
        return $this->decodeRenderedPdfPage($pagePngPath);
    }

    public function getPdfRenderTimeoutSeconds(): int
    {
        return $this->renderTimeoutSeconds;
    }

    public function getLongEdgeOfKind(string $kind): int
    {
        return self::DEFAULT_KIND_SETTINGS[$kind]['longEdge'];
    }

    public function getMaxSourcePixels(): int
    {
        return self::DEFAULT_MAX_SOURCE_PIXELS;
    }

    protected function createPdfRenderProcess(array $arguments, string $workingDirectory, int $timeoutSeconds, bool $isMultiTenantMode): Process
    {
        if ($this->isRenderReplacedBySleep) {
            return IsolatedProcess::create('sleep', [(string)($timeoutSeconds + 5)], $workingDirectory, $timeoutSeconds);
        }
        return parent::createPdfRenderProcess($arguments, $workingDirectory, $timeoutSeconds, $isMultiTenantMode);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDerivativeSourceException;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\PdfRenderTestDriveBlobDerivativesService;
use PHPUnit\Framework\TestCase;

/**
 * Previews of PDFs ({@see DriveBlobDerivativesService}): the source types, page 1 drawn by pdftoppm at the PREVIEW
 * edge, a refused or timed-out render FAILED as `PDF_UNRENDERABLE`, and the drawn PNG read only within its caps
 */
class DriveBlobPdfDerivativesTest extends TestCase
{
    protected ?string $workingDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('pdf-derive-test');
    }

    protected function tearDown(): void
    {
        if ($this->workingDirectory !== null) {
            IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        }
        parent::tearDown();
    }

    public function testAPdfIsADerivativeSourceButNoPicture(): void
    {
        $this->assertTrue(DriveBlobDerivativesService::isPdfSourceContentType('application/pdf'));
        $this->assertTrue(DriveBlobDerivativesService::isDerivativeSourceContentType('Application/PDF; charset=binary'));
        $this->assertFalse(DriveBlobDerivativesService::isPictureSourceContentType('application/pdf'));
        $this->assertTrue(DriveBlobDerivativesService::isDerivativeSourceContentType('image/png'));
        $this->assertFalse(DriveBlobDerivativesService::isDerivativeSourceContentType('application/postscript'));
        $this->assertFalse(DriveBlobDerivativesService::isPdfSourceContentType('application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'an Office document goes through its rendition');
        $this->assertFalse(DriveBlobDerivativesService::isDerivativeSourceContentType('application/msword'), 'legacy Office formats have no rendition');
    }

    public function testPageOneIsDrawnAtThePreviewEdge(): void
    {
        $service = $this->createServiceWithRenderer();
        file_put_contents($this->workingDirectory . '/' . DriveBlobDerivativesService::PDF_SOURCE_FILE_NAME, DrivePdfFixtures::buildPdf(842, 595, 2));
        $pagePngPath = $service->renderFirstPdfPageForTest($this->workingDirectory);
        $imagick = $service->decodeRenderedPdfPageForTest($pagePngPath);
        $this->assertSame([2048, 1448], [$imagick->getImageWidth(), $imagick->getImageHeight()], 'landscape A4, long edge 2048');
        $imagick->clear();
    }

    public function testAnEncryptedOrBrokenPdfIsUnrenderable(): void
    {
        $service = $this->createServiceWithRenderer();
        foreach ([DrivePdfFixtures::buildEncryptedPdf(), DrivePdfFixtures::buildBrokenPdf()] as $pdfBytes) {
            file_put_contents($this->workingDirectory . '/' . DriveBlobDerivativesService::PDF_SOURCE_FILE_NAME, $pdfBytes);
            try {
                $service->renderFirstPdfPageForTest($this->workingDirectory);
                $this->fail('a PDF pdftoppm refuses gives no page');
            } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
                $this->assertSame(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, $driveDerivativeSourceException->failureReasonCode);
                $this->assertFalse($driveDerivativeSourceException->isNotApplicable);
            }
        }
    }

    public function testARenderPastItsTimeoutIsUnrenderable(): void
    {
        $service = new PdfRenderTestDriveBlobDerivativesService();
        $service->isRenderReplacedBySleep = true;
        $service->renderTimeoutSeconds = 1;
        $startedAt = microtime(true);
        try {
            $service->renderFirstPdfPageForTest($this->workingDirectory);
            $this->fail('a render past its timeout gives no page');
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, $driveDerivativeSourceException->failureReasonCode);
            $this->assertStringContainsString('within 1 seconds', $driveDerivativeSourceException->getMessage());
        }
        $this->assertLessThan(15, microtime(true) - $startedAt);
    }

    public function testTheDrawnPageIsReadOnlyWithinItsCaps(): void
    {
        $service = new PdfRenderTestDriveBlobDerivativesService();
        $pagePngPath = $this->workingDirectory . '/page.png';
        file_put_contents($pagePngPath, DrivePictureFixtures::buildPng(3000, 20));
        try {
            $service->decodeRenderedPdfPageForTest($pagePngPath);
            $this->fail('a page beyond the PREVIEW edge is refused');
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, $driveDerivativeSourceException->failureReasonCode);
        }
        file_put_contents($pagePngPath, "GIF89a" . str_repeat("\0", 64));
        try {
            $service->decodeRenderedPdfPageForTest($pagePngPath);
            $this->fail('anything but a PNG is refused');
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, $driveDerivativeSourceException->failureReasonCode);
        }
    }

    protected function createServiceWithRenderer(): PdfRenderTestDriveBlobDerivativesService
    {
        $service = new PdfRenderTestDriveBlobDerivativesService();
        $unavailabilityReason = $service->findPdfRendererUnavailabilityReason(false);
        if ($unavailabilityReason !== null) {
            $this->markTestSkipped($unavailabilityReason);
        }
        return $service;
    }
}

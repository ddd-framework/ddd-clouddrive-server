<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveOcrSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDriveServer\Support\SandboxRefusingDriveOcrService;
use PHPUnit\Framework\TestCase;

/**
 * Several sandbox runs in one working directory (pdftotext, then a render and a tesseract run per scanned page): each
 * run has an info file of its own and the working directory's removal takes them all; a tool that cannot be started
 * leaves the PDF waiting for OCR, and a failed extraction stays selectable by the text backfill.
 */
class DriveSandboxRunsPerWorkingDirectoryTest extends TestCase
{
    protected string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-runs-test');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workingDirectory)) {
            IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        }
    }

    public function testTwoSandboxRunsInOneWorkingDirectoryHaveAnInfoFileEachAndTheRemovalTakesBoth(): void
    {
        $firstInfoPath = IsolatedProcess::createSandboxInfoFile($this->workingDirectory);
        $secondInfoPath = IsolatedProcess::createSandboxInfoFile($this->workingDirectory);

        self::assertNotSame($firstInfoPath, $secondInfoPath, 'the second run in the same directory gets its own file (mgamadeus/ddd 4.7.1)');
        self::assertFileExists($firstInfoPath);
        self::assertFileExists($secondInfoPath);
        IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        self::assertFileDoesNotExist($firstInfoPath);
        self::assertFileDoesNotExist($secondInfoPath);
    }

    public function testAToolThatCannotStartLeavesThePdfWaitingForOcr(): void
    {
        $sandboxRefusingDriveOcrService = new SandboxRefusingDriveOcrService();

        $driveOcrResult = $sandboxRefusingDriveOcrService->readPagesByOcr($this->workingDirectory, [1, 2, 3], new DriveOcrSettings(), true);

        self::assertSame(DriveDocumentText::OCR_STATE_UNAVAILABLE, $driveOcrResult->state, 'not FAILED: the backfill takes it again');
        self::assertSame(1, $sandboxRefusingDriveOcrService->startAttempts, 'the remaining pages are not tried');
        $waitingText = DriveDocumentText::forPages(['', '']);
        $waitingText->reason = DriveDocumentText::REASON_NO_TEXT_LAYER;
        $waitingText->ocrState = $driveOcrResult->state;
        self::assertTrue(DriveDocumentTextService::isBackfillCandidate($waitingText, DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER));
    }

    public function testAFailedExtractionIsTakenByTheBackfillOfItsReasonOnly(): void
    {
        $failedExtraction = DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED);
        $noSandbox = DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_SANDBOX_UNAVAILABLE);
        $tooLarge = DriveDocumentText::withoutText(DriveDocumentText::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_TOO_LARGE);

        self::assertTrue(DriveDocumentTextService::isBackfillCandidate($failedExtraction, DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED));
        self::assertTrue(DriveDocumentTextService::isBackfillCandidate($noSandbox, DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED));
        self::assertFalse(DriveDocumentTextService::isBackfillCandidate($tooLarge, DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED));
        self::assertFalse(DriveDocumentTextService::isBackfillCandidate($failedExtraction, DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER), 'the default reason is unchanged');
    }
}

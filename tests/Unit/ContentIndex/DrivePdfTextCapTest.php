<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDriveServer\Support\FakePdfToTextDriveDocumentTextService;
use PHPUnit\Framework\TestCase;

/**
 * A hostile PDF cannot run the drive_derive worker out of memory: `pdftotext` is read from stdout up to
 * `maxExtractedTextBytes` and stopped there, its error output is discarded, `-l` caps the pages, and a tool that
 * fails or runs too long is a failure, never a throw.
 */
class DrivePdfTextCapTest extends TestCase
{
    protected const int TEXT_CAP_BYTES = 1024 * 1024;

    protected string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('pdf-text-cap-test');
        file_put_contents($this->workingDirectory . '/source.pdf', "%PDF-1.4\n");
    }

    protected function tearDown(): void
    {
        IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        foreach (glob(sys_get_temp_dir() . '/fake-pdftotext-*') ?: [] as $fakeBinary) {
            @unlink($fakeBinary);
        }
    }

    public function testEndlessTextEndsAtTheCapWithoutExhaustingMemory(): void
    {
        // endless stdout after 5 MB of stderr; the arguments are kept for the assertion
        $argumentsFile = $this->workingDirectory . '/arguments.txt';
        $fakeBinary = $this->writeFakePdfToText(
            'printf "%s " "$@" > ' . escapeshellarg($argumentsFile) . "\n"
            . "yes 'warning: broken xref' | head -c 5000000 >&2\n"
            . "exec yes 'page text of a hostile pdf'\n"
        );
        $driveContentIndexSettings = $this->buildSettings(30);
        $memoryBefore = memory_get_usage();

        $driveDocumentText = (new FakePdfToTextDriveDocumentTextService($fakeBinary))->readPdfTextOfWorkingDirectoryForTest($this->workingDirectory, $driveContentIndexSettings);

        $readBytes = array_sum(array_map('strlen', $driveDocumentText->pageTexts));
        self::assertSame(DriveDocumentText::STATE_READY, $driveDocumentText->state);
        self::assertGreaterThan(0, $readBytes);
        self::assertLessThanOrEqual(self::TEXT_CAP_BYTES, $readBytes);
        self::assertLessThan(16 * 1024 * 1024, memory_get_usage() - $memoryBefore);
        self::assertStringContainsString('-l 7 ', (string)file_get_contents($argumentsFile));
        self::assertStringContainsString(' - ', (string)file_get_contents($argumentsFile), 'the text comes from stdout');
    }

    public function testAFailingToolIsAFailure(): void
    {
        $fakeBinary = $this->writeFakePdfToText("echo 'Syntax Error: broken' >&2\nexit 1\n");

        $driveDocumentText = (new FakePdfToTextDriveDocumentTextService($fakeBinary))->readPdfTextOfWorkingDirectoryForTest($this->workingDirectory, $this->buildSettings(30));

        self::assertSame(DriveDocumentText::STATE_FAILED, $driveDocumentText->state);
        self::assertSame(DriveDocumentText::REASON_EXTRACTION_FAILED, $driveDocumentText->reason);
    }

    public function testAToolPastItsTimeoutIsAFailureNotAThrow(): void
    {
        $fakeBinary = $this->writeFakePdfToText("exec sleep 30\n");

        $startedAt = microtime(true);
        $driveDocumentText = (new FakePdfToTextDriveDocumentTextService($fakeBinary))->readPdfTextOfWorkingDirectoryForTest($this->workingDirectory, $this->buildSettings(1));

        self::assertSame(DriveDocumentText::STATE_FAILED, $driveDocumentText->state);
        self::assertLessThan(15, microtime(true) - $startedAt);
    }

    protected function buildSettings(int $timeoutSeconds): DriveContentIndexSettings
    {
        return DriveContentIndexSettings::fromArray([
            'maxExtractedTextBytes' => self::TEXT_CAP_BYTES,
            'maxExtractedPages' => 7,
            'extractionTimeoutSeconds' => $timeoutSeconds,
        ]);
    }

    protected function writeFakePdfToText(string $scriptBody): string
    {
        $fakeBinary = sys_get_temp_dir() . '/fake-pdftotext-' . bin2hex(random_bytes(6));
        file_put_contents($fakeBinary, "#!/bin/sh\n" . $scriptBody);
        chmod($fakeBinary, 0700);
        return $fakeBinary;
    }
}

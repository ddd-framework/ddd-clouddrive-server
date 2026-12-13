<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveOcrSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveOcrService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\FakeToolsDriveOcrService;
use DDD\Tests\CloudDriveServer\Support\OcrTestDriveDocumentTextService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * OCR of scanned PDFs: the pages without a text layer are read by tesseract (a real run where poppler and tesseract
 * are installed; the image build runs it with the image's binaries), marked by page; the caps of pages and seconds
 * hold and keep what was read; OCR off or missing tools leave the document waiting for the backfill; a text stored
 * before OCR reads as never tried.
 */
class DrivePdfOcrTest extends TestCase
{
    protected string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('pdf-ocr-test');
    }

    protected function tearDown(): void
    {
        IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        foreach (glob(sys_get_temp_dir() . '/fake-ocr-tool-*') ?: [] as $fakeBinary) {
            @unlink($fakeBinary);
        }
    }

    public function testTheScannedPagesOfAPdfAreReadByTesseractAndMarkedByPage(): void
    {
        $executableFinder = new ExecutableFinder();
        foreach (['pdftotext', 'pdftoppm', 'tesseract'] as $binary) {
            if ($executableFinder->find($binary) === null) {
                $this->markTestSkipped("Needs $binary (the image build runs this test with the image's binaries).");
            }
        }
        file_put_contents($this->workingDirectory . '/source.pdf', DrivePdfFixtures::buildScannedPdf(
            ['The heat pump needs service', 'This page has a real text layer of its own', 'Invoice number 4711 paid'],
            [1]
        ));

        $driveDocumentText = (new OcrTestDriveDocumentTextService(new DriveOcrService()))->readPdfTextWithOcrForTest($this->workingDirectory, $this->buildSettings([]));

        self::assertSame(DriveDocumentText::STATE_READY, $driveDocumentText->state);
        self::assertSame(DriveDocumentText::OCR_STATE_READ, $driveDocumentText->ocrState);
        self::assertSame([1, 3], $driveDocumentText->ocrPageNumbers);
        self::assertSame(['deu', 'eng'], $driveDocumentText->ocrLanguages);
        self::assertStringContainsStringIgnoringCase('heat pump', $driveDocumentText->pageTexts[0]);
        self::assertStringContainsString('real text layer', $driveDocumentText->pageTexts[1]);
        self::assertStringContainsString('4711', $driveDocumentText->pageTexts[2]);
        self::assertTrue($driveDocumentText->isPageReadByOcr(3));
        self::assertFalse($driveDocumentText->isPageReadByOcr(2));
        self::assertFalse($driveDocumentText->isWaitingForOcr());
        self::assertFileDoesNotExist($this->workingDirectory . '/' . DriveOcrService::PAGE_IMAGE_BASE_NAME . '.png');
    }

    public function testAtMostMaxPagesAreReadAndTheArgumentsAreTheConfiguredOnes(): void
    {
        $argumentsFile = $this->workingDirectory . '/arguments.txt';
        $driveOcrService = $this->createFakeToolsOcrService('echo "page text"' . "\n", $argumentsFile);

        $driveOcrResult = $driveOcrService->readPagesByOcr($this->workingDirectory, [1, 2, 3, 4, 5], DriveOcrSettings::fromArray(['maxPages' => 2, 'languages' => ['fra', '../x', 'eng'], 'resolutionDpi' => 150]), false);

        self::assertSame(DriveDocumentText::OCR_STATE_READ, $driveOcrResult->state);
        self::assertSame([1, 2], $driveOcrResult->pageNumbers);
        self::assertTrue($driveOcrResult->isCut);
        $arguments = (string)file_get_contents($argumentsFile);
        self::assertStringContainsString('-f 2 -l 2 -r 150 -gray -png -singlefile source.pdf ocr-page', $arguments);
        self::assertStringContainsString('ocr-page.png stdout -l fra+eng --psm 3', $arguments, 'a value that is no language name never becomes an argument');
    }

    public function testTheTimeOfADocumentIsCappedAndThePagesReadSoFarAreKept(): void
    {
        $driveOcrService = $this->createFakeToolsOcrService("if [ -f slow ]; then exec sleep 30; fi\ntouch slow\necho first page\n");

        $startedAt = microtime(true);
        $driveOcrResult = $driveOcrService->readPagesByOcr($this->workingDirectory, [1, 2, 3], DriveOcrSettings::fromArray(['maxDocumentSeconds' => 2, 'pageTimeoutSeconds' => 60]), false);

        self::assertLessThan(15, microtime(true) - $startedAt);
        self::assertSame([1], $driveOcrResult->pageNumbers);
        self::assertSame('first page', $driveOcrResult->pageTexts[0]);
        self::assertTrue($driveOcrResult->isCut);
        self::assertSame(DriveDocumentText::OCR_STATE_READ, $driveOcrResult->state);
    }

    public function testFailingToolsAreAFailureNeverAThrow(): void
    {
        $driveOcrService = $this->createFakeToolsOcrService("echo broken >&2\nexit 1\n");

        $driveOcrResult = $driveOcrService->readPagesByOcr($this->workingDirectory, [1], new DriveOcrSettings(), false);

        self::assertSame(DriveDocumentText::OCR_STATE_FAILED, $driveOcrResult->state);
        self::assertSame([], $driveOcrResult->pageNumbers);
    }

    public function testOcrOffOrMissingToolsLeaveTheDocumentWaitingForTheBackfill(): void
    {
        file_put_contents($this->workingDirectory . '/source.pdf', "%PDF-1.4\n");
        $fakePdfToTextService = new OcrTestDriveDocumentTextService(new FakeToolsDriveOcrService('/nonexistent/pdftoppm', '/nonexistent/tesseract'));
        $withoutTextLayer = DriveDocumentText::forPages(['', '  ']);

        $missingTools = $fakePdfToTextService->addOcrTextOfPagesWithoutTextLayer($withoutTextLayer, $this->workingDirectory, $this->buildSettings([]), false);
        $switchedOff = $fakePdfToTextService->addOcrTextOfPagesWithoutTextLayer($withoutTextLayer, $this->workingDirectory, $this->buildSettings(['enabled' => false]), false);

        self::assertSame(DriveDocumentText::OCR_STATE_UNAVAILABLE, $missingTools->ocrState);
        self::assertSame(DriveDocumentText::REASON_NO_TEXT_LAYER, $missingTools->reason);
        self::assertTrue($missingTools->isWaitingForOcr());
        self::assertSame(DriveDocumentText::OCR_STATE_OFF, $switchedOff->ocrState);
        self::assertTrue($switchedOff->isWaitingForOcr());
    }

    public function testAPdfWithATextLayerIsNotReadByOcr(): void
    {
        $driveOcrService = $this->createFakeToolsOcrService("echo never\n");
        $withTextLayer = DriveDocumentText::forPages(['A page with plenty of real text on it', 'And a second page full of text as well']);

        $driveDocumentText = (new OcrTestDriveDocumentTextService($driveOcrService))->addOcrTextOfPagesWithoutTextLayer($withTextLayer, $this->workingDirectory, $this->buildSettings([]), false);

        self::assertNull($driveDocumentText->ocrState);
        self::assertSame([], $driveDocumentText->ocrPageNumbers);
    }

    public function testAStoredTextKeepsItsOcrMarksAndAnOlderOneReadsAsNeverTried(): void
    {
        $driveDocumentText = DriveDocumentText::forPages(['scanned text', 'typed text']);
        $driveDocumentText->ocrPageNumbers = [1];
        $driveDocumentText->ocrState = DriveDocumentText::OCR_STATE_READ;
        $driveDocumentText->ocrLanguages = ['deu'];

        $readBack = DriveDocumentText::fromStoredJson($driveDocumentText->toStoredJson());
        $legacy = DriveDocumentText::fromStoredJson('{"state":"NOT_APPLICABLE","reason":"NO_TEXT_LAYER","generatorVersion":1,"textSha256":"","pageTexts":[""]}');

        self::assertSame([1], $readBack->ocrPageNumbers);
        self::assertSame(DriveDocumentText::OCR_STATE_READ, $readBack->ocrState);
        self::assertSame(['deu'], $readBack->ocrLanguages);
        self::assertNull($legacy->ocrState);
        self::assertSame([], $legacy->ocrPageNumbers);
        self::assertTrue($legacy->isWaitingForOcr());
    }

    public function testTheSettingsKeepOnlyLanguageNames(): void
    {
        self::assertSame(['deu', 'chi_sim'], DriveOcrSettings::filterLanguages(['deu', 'chi_sim', '-l', 'eng;rm', 'deu', 7]));
        self::assertSame(['deu', 'eng'], DriveContentIndexSettings::fromArray([])->ocr->languages);
        self::assertTrue(DriveContentIndexSettings::fromArray([])->ocr->isActive());
        self::assertFalse(DriveContentIndexSettings::fromArray(['ocr' => ['maxPages' => 0]])->ocr->isActive());
    }

    /** @param array<string, mixed> $ocrConfig */
    protected function buildSettings(array $ocrConfig): DriveContentIndexSettings
    {
        return DriveContentIndexSettings::fromArray(['extractionTimeoutSeconds' => 30, 'ocr' => $ocrConfig]);
    }

    /** A fake pdftoppm that writes the page image, and a fake tesseract running `$ocrScriptBody` */
    protected function createFakeToolsOcrService(string $ocrScriptBody, ?string $argumentsFile = null): FakeToolsDriveOcrService
    {
        $recordArguments = $argumentsFile !== null ? 'printf "%s " "$@" >> ' . escapeshellarg($argumentsFile) . "\necho >> " . escapeshellarg($argumentsFile) . "\n" : '';
        $fakeRenderer = $this->writeFakeTool($recordArguments . "touch ocr-page.png\n");
        $fakeTesseract = $this->writeFakeTool($recordArguments . $ocrScriptBody);
        return new FakeToolsDriveOcrService($fakeRenderer, $fakeTesseract);
    }

    protected function writeFakeTool(string $scriptBody): string
    {
        $fakeBinary = sys_get_temp_dir() . '/fake-ocr-tool-' . bin2hex(random_bytes(6));
        file_put_contents($fakeBinary, "#!/bin/sh\n" . $scriptBody);
        chmod($fakeBinary, 0700);
        return $fakeBinary;
    }
}

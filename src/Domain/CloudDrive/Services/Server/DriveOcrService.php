<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveOcrResult;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveOcrSettings;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;
use Symfony\Component\Process\ExecutableFinder;

/**
 * OCR of the pages of a PDF without a text layer (a scan), for the content index: each page is drawn alone by poppler's
 * `pdftoppm` (`-r <resolutionDpi> -gray`, a PNG in the job's working directory) and read by `tesseract` (`-l deu+eng`,
 * text to stdout), both isolated processes with a time limit per page, in multi-tenant mode each in a sandbox of its own
 * (never without one). At most `contentIndex.ocr.maxPages` pages and `maxDocumentSeconds` seconds per document: past a
 * cap the pages read so far are kept ({@see DriveOcrResult::$isCut}). Never ImageMagick, never Ghostscript. Runs on
 * `drive_derive` only (called by {@see DriveDocumentTextService}), never in a web process. The text is foreign.
 */
class DriveOcrService extends Service
{
    public const string PAGE_RENDER_BINARY = 'pdftoppm';

    public const string OCR_BINARY = 'tesseract';

    /** The page image of one page in the working directory (removed after the page is read) */
    public const string PAGE_IMAGE_BASE_NAME = 'ocr-page';

    /** Characters of text OCR keeps of one page at most (a page of dense small print is about 6000) */
    public const int MAX_PAGE_CHARACTERS = 20000;

    /** Why OCR cannot run here; null when it can (both tools found, and a sandbox in multi-tenant mode) */
    public function findUnavailabilityReason(bool $isMultiTenantMode): ?string
    {
        $executableFinder = new ExecutableFinder();
        foreach ([$this->getPageRenderBinary(), $this->getOcrBinary()] as $binary) {
            if (!str_contains($binary, '/') && $executableFinder->find($binary) === null) {
                return sprintf('%s is not installed', $binary);
            }
            if (str_contains($binary, '/') && !is_executable($binary)) {
                return sprintf('%s is not executable', $binary);
            }
        }
        if ($isMultiTenantMode && !IsolatedProcess::isSandboxAvailable()) {
            return 'no process sandbox (bubblewrap) in multi-tenant mode';
        }
        return null;
    }

    /**
     * What keeps OCR from reading with these settings, for L1 and the operator: the tools, the sandbox, a language
     * whose data is not installed (`tesseract --list-langs`); null when OCR is off or can read.
     */
    public function findOcrProblem(DriveOcrSettings $driveOcrSettings, bool $isMultiTenantMode): ?string
    {
        if (!$driveOcrSettings->isActive()) {
            return null;
        }
        $unavailabilityReason = $this->findUnavailabilityReason($isMultiTenantMode);
        if ($unavailabilityReason !== null) {
            return 'OCR is on but cannot run: ' . $unavailabilityReason;
        }
        $installedLanguages = $this->findInstalledLanguages();
        if ($installedLanguages === null) {
            return 'OCR is on but tesseract does not list its languages';
        }
        $missingLanguages = array_values(array_diff($driveOcrSettings->languages, $installedLanguages));
        return $missingLanguages !== [] ? sprintf('OCR languages without their data (tesseract-ocr-%s): %s', implode(', tesseract-ocr-', $missingLanguages), implode(', ', $missingLanguages)) : null;
    }

    /**
     * The languages tesseract has data for (`tesseract --list-langs`); null when it does not answer
     *
     * @return string[]|null
     */
    public function findInstalledLanguages(): ?array
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory();
        try {
            $process = IsolatedProcess::create($this->getOcrBinary(), ['--list-langs'], $workingDirectory, 10);
            $process->run();
            if (!$process->isSuccessful()) {
                return null;
            }
            $installedLanguages = [];
            // the first line is a header ("List of available languages in …"), every further line one language
            foreach (preg_split('/\R/', $process->getOutput() . "\n" . $process->getErrorOutput()) ?: [] as $line) {
                $line = trim($line);
                if (preg_match(DriveOcrSettings::LANGUAGE_PATTERN, $line) === 1) {
                    $installedLanguages[] = $line;
                }
            }
            return array_values(array_unique($installedLanguages));
        } catch (Throwable) {
            return null;
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /**
     * Reads the given pages of `source.pdf` in the working directory by OCR, in order, within the settings' caps.
     *
     * @param int[] $pageNumbers 1-based pages without a text layer, in order
     */
    public function readPagesByOcr(string $workingDirectory, array $pageNumbers, DriveOcrSettings $driveOcrSettings, bool $isMultiTenantMode): DriveOcrResult
    {
        if (!$driveOcrSettings->isActive()) {
            return DriveOcrResult::withState(DriveDocumentText::OCR_STATE_OFF);
        }
        $unavailabilityReason = $this->findUnavailabilityReason($isMultiTenantMode);
        if ($unavailabilityReason !== null) {
            DDDService::instance()->getLogger()->info('[CloudDrive] OCR unavailable: ' . $unavailabilityReason);
            return DriveOcrResult::withState(DriveDocumentText::OCR_STATE_UNAVAILABLE);
        }
        $driveOcrResult = new DriveOcrResult();
        $driveOcrResult->languages = $driveOcrSettings->languages;
        $pagesToRead = array_slice(array_values(array_unique(array_map('intval', $pageNumbers))), 0, $driveOcrSettings->maxPages);
        $driveOcrResult->isCut = count($pagesToRead) < count(array_unique($pageNumbers));
        $deadline = microtime(true) + $driveOcrSettings->maxDocumentSeconds;
        $failedPageCount = 0;
        foreach ($pagesToRead as $pageNumber) {
            $remainingSeconds = (int)floor($deadline - microtime(true));
            if ($remainingSeconds < 1) {
                $driveOcrResult->isCut = true;
                break;
            }
            $timeoutSeconds = min($driveOcrSettings->pageTimeoutSeconds, $remainingSeconds);
            try {
                $pageText = $this->readPageByOcr($workingDirectory, $pageNumber, $driveOcrSettings, $timeoutSeconds, $isMultiTenantMode);
            } catch (InternalErrorException $internalErrorException) {
                // the tools could not be started (no sandbox, no binary): not the document's fault, OCR is unavailable
                // and the PDF stays waiting for it (the text backfill takes it again)
                DDDService::instance()->getLogger()->warning('[CloudDrive] OCR could not start a tool: ' . substr($internalErrorException->getMessage(), 0, 300));
                return DriveOcrResult::withState(DriveDocumentText::OCR_STATE_UNAVAILABLE);
            }
            if ($pageText === null) {
                $failedPageCount++;
                continue;
            }
            $driveOcrResult->pageNumbers[] = $pageNumber;
            $driveOcrResult->pageTexts[] = $pageText;
        }
        $hasText = trim(implode('', $driveOcrResult->pageTexts)) !== '';
        if ($hasText) {
            $driveOcrResult->state = DriveDocumentText::OCR_STATE_READ;
        } elseif ($failedPageCount > 0 && $driveOcrResult->pageNumbers === []) {
            $driveOcrResult->state = DriveDocumentText::OCR_STATE_FAILED;
        } else {
            $driveOcrResult->state = DriveDocumentText::OCR_STATE_EMPTY;
        }
        return $driveOcrResult;
    }

    /**
     * The arguments of tesseract for one page image: text to stdout, the languages, automatic page segmentation
     *
     * @param string[] $languages
     * @return string[]
     */
    public static function buildOcrArguments(string $pageImageFileName, array $languages): array
    {
        $ocrArguments = [$pageImageFileName, 'stdout'];
        if ($languages !== []) {
            $ocrArguments[] = '-l';
            $ocrArguments[] = implode('+', $languages);
        }
        $ocrArguments[] = '--psm';
        $ocrArguments[] = '3';
        return $ocrArguments;
    }

    /**
     * The arguments of pdftoppm for one page: grey, at the resolution, one PNG named {@see PAGE_IMAGE_BASE_NAME}
     *
     * @return string[]
     */
    public static function buildPageRenderArguments(int $pageNumber, int $resolutionDpi): array
    {
        return ['-f', (string)$pageNumber, '-l', (string)$pageNumber, '-r', (string)$resolutionDpi, '-gray', '-png', '-singlefile', 'source.pdf', self::PAGE_IMAGE_BASE_NAME];
    }

    /**
     * Draws one page and reads it; the text (normalised, capped), or null when a tool failed or ran out of time. The
     * page image is removed after the read.
     */
    protected function readPageByOcr(string $workingDirectory, int $pageNumber, DriveOcrSettings $driveOcrSettings, int $timeoutSeconds, bool $isMultiTenantMode): ?string
    {
        $pageImageFileName = self::PAGE_IMAGE_BASE_NAME . '.png';
        $pageImagePath = $workingDirectory . '/' . $pageImageFileName;
        try {
            $renderProcess = $this->createToolProcess($this->getPageRenderBinary(), static::buildPageRenderArguments($pageNumber, $driveOcrSettings->resolutionDpi), $workingDirectory, $timeoutSeconds, $isMultiTenantMode);
            $renderProcess->run();
            if (!$renderProcess->isSuccessful() || !is_file($pageImagePath)) {
                DDDService::instance()->getLogger()->info(sprintf('[CloudDrive] OCR: page %d not drawn (exit code %s)', $pageNumber, (string)$renderProcess->getExitCode()));
                return null;
            }
            $ocrProcess = $this->createToolProcess($this->getOcrBinary(), static::buildOcrArguments($pageImageFileName, $driveOcrSettings->languages), $workingDirectory, $timeoutSeconds, $isMultiTenantMode);
            $ocrProcess->run();
            if (!$ocrProcess->isSuccessful()) {
                DDDService::instance()->getLogger()->info(sprintf('[CloudDrive] OCR: page %d not read (exit code %s)', $pageNumber, (string)$ocrProcess->getExitCode()));
                return null;
            }
            return static::normalizeOcrText($ocrProcess->getOutput());
        } catch (ProcessExceptionInterface $processException) {
            DDDService::instance()->getLogger()->info(sprintf('[CloudDrive] OCR: page %d failed: %s', $pageNumber, substr($processException->getMessage(), 0, 300)));
            return null;
        } finally {
            if (is_file($pageImagePath)) {
                @unlink($pageImagePath);
            }
        }
    }

    /** tesseract's text as UTF-8 without form feeds and NUL (they separate pages in the stored text), capped */
    public static function normalizeOcrText(string $ocrOutput): string
    {
        $text = DriveDocumentTextService::convertToUtf8($ocrOutput);
        $text = str_replace(["\f", "\r\n", "\r"], ["\n", "\n", "\n"], $text);
        $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);
        return trim(mb_substr($text, 0, self::MAX_PAGE_CHARACTERS));
    }

    /** One tool's process (in multi-tenant mode in a sandbox of its own), not started */
    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, int $timeoutSeconds, bool $isMultiTenantMode): Process
    {
        if ($isMultiTenantMode) {
            return IsolatedProcess::createSandboxed($binary, $arguments, $workingDirectory, null, $timeoutSeconds)->process;
        }
        return IsolatedProcess::create($binary, $arguments, $workingDirectory, $timeoutSeconds);
    }

    protected function getPageRenderBinary(): string
    {
        return self::PAGE_RENDER_BINARY;
    }

    protected function getOcrBinary(): string
    {
        return self::OCR_BINARY;
    }
}

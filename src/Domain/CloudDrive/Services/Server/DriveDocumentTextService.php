<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentTexts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveTextMessage;
use DDD\Infrastructure\ObjectStorage\ParallelReadableObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The `TEXT` of a blob for the content index (plan 14 › What is indexed), stored as JSON next to the blob
 * (`<storageKey>.index-text.json`, deleted with the blob by {@see DriveBlobsService::deleteDerivedObjects()}): PDF from
 * its text layer by `pdftotext` (poppler-utils, an isolated process; in multi-tenant mode always in a sandbox of its
 * own, never without one), plain text, Markdown, code and CSV directly (the first 4 MB), Office and OpenDocument
 * through Core's `DocumentTextExtractionService` when the installed Core has it. A PDF without a text layer gives no
 * passages (no OCR yet). Runs on `drive_derive` only, never in a web process.
 */
class DriveDocumentTextService extends Service
{
    public const string TEXT_OBJECT_SUFFIX = '.index-text.json';

    /** Core's document text extraction (mgamadeus/ddd from 4.5): Word, Excel, PowerPoint, OpenDocument */
    public const string CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE = 'DDD\\Infrastructure\\Services\\DocumentTextExtractionService';

    public const string PDF_CONTENT_TYPE = 'application/pdf';

    public const string PDF_TO_TEXT_BINARY = 'pdftotext';

    /** Bytes of a text file read for the index (the passages of a file are capped anyway: `chunk.maxPerFile`) */
    public const int MAX_TEXT_FILE_BYTES = 4 * 1024 * 1024;

    /** Families whose text Core's extraction reads (when installed) */
    public const array OFFICE_FAMILIES = [DriveFileFamily::FAMILY_DOCUMENT, DriveFileFamily::FAMILY_SPREADSHEET, DriveFileFamily::FAMILY_PRESENTATION];

    /** Whether a file of this type can have text for the index at all (the index job asks before it dispatches) */
    public function isTextExtractable(?string $contentType, string $fileName): bool
    {
        $family = DriveFileFamily::findFamily($contentType, $fileName);
        if ($family === DriveFileFamily::FAMILY_PDF || in_array($family, DriveFileFamily::TEXTUAL_FAMILIES, true)) {
            return true;
        }
        return in_array($family, self::OFFICE_FAMILIES, true) && class_exists(self::CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE);
    }

    /** The stored text of a blob; null when none is stored yet (or the stored one is unreadable) */
    public function findTextOfBlob(DriveBlob $driveBlob): ?DriveDocumentText
    {
        try {
            $storedJson = $this->getDriveBlobsService()->getObjectStorage()->getObjectContent(static::buildTextStorageKey((string)$driveBlob->storageKey));
        } catch (Throwable) {
            return null;
        }
        return $storedJson !== null ? DriveDocumentText::fromStoredJson($storedJson) : null;
    }

    /**
     * The stored texts of several blobs, read together: in one parallel round on a store that reads several objects at
     * once ({@see ParallelReadableObjectStorage}), else one after another. Blobs without a (readable) stored text are
     * absent.
     *
     * @param DriveBlob[] $driveBlobs
     * @return DriveBlobDocumentTexts the texts, one per blob ({@see DriveBlobDocumentTexts::findTextOfBlob()})
     */
    public function findTextsOfBlobs(array $driveBlobs): DriveBlobDocumentTexts
    {
        $driveBlobDocumentTexts = new DriveBlobDocumentTexts();
        $blobIdsByTextKey = [];
        foreach ($driveBlobs as $driveBlob) {
            if ($driveBlob instanceof DriveBlob && (string)$driveBlob->storageKey !== '') {
                $blobIdsByTextKey[static::buildTextStorageKey((string)$driveBlob->storageKey)] = (int)$driveBlob->id;
            }
        }
        if ($blobIdsByTextKey === []) {
            return $driveBlobDocumentTexts;
        }
        $storedJsonsByKey = [];
        try {
            $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
            if ($objectStorage instanceof ParallelReadableObjectStorage) {
                $storedJsonsByKey = $objectStorage->getObjectContents(array_keys($blobIdsByTextKey));
            } else {
                foreach (array_keys($blobIdsByTextKey) as $textKey) {
                    $storedJsonsByKey[$textKey] = $objectStorage->getObjectContent((string)$textKey);
                }
            }
        } catch (Throwable) {
            return $driveBlobDocumentTexts;
        }
        foreach ($blobIdsByTextKey as $textKey => $driveBlobId) {
            $storedJson = $storedJsonsByKey[$textKey] ?? null;
            $driveDocumentText = is_string($storedJson) ? DriveDocumentText::fromStoredJson($storedJson) : null;
            if ($driveDocumentText !== null) {
                $driveBlobDocumentText = DriveBlobDocumentText::create($driveBlobId, $driveDocumentText);
                $driveBlobDocumentTexts->add($driveBlobDocumentText);
            }
        }
        return $driveBlobDocumentTexts;
    }

    /** Asks for a blob's text on `drive_derive` (the job writes the index tasks of its files when it is done) */
    public function dispatchTextDerivation(DriveBlob $driveBlob, string $fileName): void
    {
        (new DriveDeriveTextMessage((int)$driveBlob->id, $fileName))->dispatch();
    }

    /**
     * Extracts and stores the text of a released blob, then writes an index task for every file whose current version
     * holds it. A blob that is gone or not released is skipped. Never throws for the document: a failure is stored.
     */
    public function deriveTextOfBlob(int $driveBlobId, string $fileName): ?DriveDocumentText
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
            if (!$driveBlob instanceof DriveBlob || $driveBlob->state !== DriveBlob::STATE_RELEASED) {
                return null;
            }
            $driveDocumentText = $this->extractTextOfBlob($driveBlob, $fileName);
            if (DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
                $this->getDriveBlobsService()->getObjectStorage()->putObject(
                    static::buildTextStorageKey((string)$driveBlob->storageKey),
                    $driveDocumentText->toStoredJson(),
                    'application/json'
                );
                $this->getDriveIndexTasksService()->writeTasksForFilesOfBlob($driveBlobId);
            }
            return $driveDocumentText;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /** The text of a blob, read from its stored bytes; a failure or an unsupported type as a text without pages */
    public function extractTextOfBlob(DriveBlob $driveBlob, string $fileName): DriveDocumentText
    {
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if ((int)$driveBlob->sizeBytes > $driveContentIndexSettings->maxSourceBytes) {
            return DriveDocumentText::withoutText(DriveDocumentText::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_TOO_LARGE);
        }
        $family = DriveFileFamily::findFamily($driveBlob->contentType, $fileName);
        try {
            if ($family === DriveFileFamily::FAMILY_PDF) {
                return $this->extractPdfText($driveBlob, $driveContentIndexSettings->extractionTimeoutSeconds);
            }
            if (in_array($family, DriveFileFamily::TEXTUAL_FAMILIES, true)) {
                $textBytes = (int)$driveBlob->sizeBytes > self::MAX_TEXT_FILE_BYTES
                    ? (string)$this->getDriveBlobsService()->getObjectStorage()->getObjectContentRange((string)$driveBlob->storageKey, 0, self::MAX_TEXT_FILE_BYTES)
                    : (string)$this->getDriveBlobsService()->getObjectStorage()->getObjectContent((string)$driveBlob->storageKey);
                return DriveDocumentText::forPages([static::convertToUtf8($textBytes)]);
            }
            if (in_array($family, self::OFFICE_FAMILIES, true) && class_exists(self::CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE)) {
                return $this->extractOfficeText($driveBlob, $fileName);
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning("[CloudDrive] text of drive blob {$driveBlob->id} failed: " . substr($throwable->getMessage(), 0, 300));
            return DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED);
        }
        return DriveDocumentText::withoutText(DriveDocumentText::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_UNSUPPORTED_TYPE);
    }

    /** `<storageKey>.index-text.json`: next to the blob, deleted with it */
    public static function buildTextStorageKey(string $storageKey): string
    {
        return $storageKey . self::TEXT_OBJECT_SUFFIX;
    }

    /**
     * Text bytes as UTF-8: valid UTF-8 as it is (without a BOM; a character cut at the end by a capped read dropped),
     * anything else read as Windows-1252
     */
    public static function convertToUtf8(string $textBytes): string
    {
        if (str_starts_with($textBytes, "\xEF\xBB\xBF")) {
            $textBytes = substr($textBytes, 3);
        }
        if (!mb_check_encoding($textBytes, 'UTF-8')) {
            for ($cutBytes = 1; $cutBytes <= 3; $cutBytes++) {
                // only an unfinished sequence at the end: a lead byte, then continuation bytes
                $tailBytes = substr($textBytes, -$cutBytes);
                if ((ord($tailBytes[0]) & 0xC0) !== 0xC0 || preg_match('/^.[\x80-\xBF]*$/s', $tailBytes) !== 1) {
                    continue;
                }
                $shortenedBytes = substr($textBytes, 0, -$cutBytes);
                if (mb_check_encoding($shortenedBytes, 'UTF-8')) {
                    $textBytes = $shortenedBytes;
                    break;
                }
            }
        }
        if (mb_check_encoding($textBytes, 'UTF-8')) {
            return str_replace("\0", '', $textBytes);
        }
        return str_replace("\0", '', (string)mb_convert_encoding($textBytes, 'UTF-8', 'Windows-1252'));
    }

    /**
     * The text layer of a PDF, page by page (`pdftotext` writes a form feed after every page): the blob is copied into
     * a private working directory and read by an isolated process (in multi-tenant mode in a sandbox of its own; without
     * one the PDF stays without text, `SANDBOX_UNAVAILABLE`).
     */
    protected function extractPdfText(DriveBlob $driveBlob, int $timeoutSeconds): DriveDocumentText
    {
        $isMultiTenantMode = DriveTenantContextService::instance()->isMultiTenantMode();
        if ($isMultiTenantMode && !IsolatedProcess::isSandboxAvailable()) {
            // a tenant's PDF is never parsed outside a sandbox of its own (as the converters: Converter isolation)
            return DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_SANDBOX_UNAVAILABLE);
        }
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        $driveContentIndexSettings->extractionTimeoutSeconds = $timeoutSeconds;
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $workingDirectory = $driveConverterIsolationService->createJobWorkingDirectory('index-text');
        try {
            $this->getDriveBlobsService()->getObjectStorage()->saveObjectToFile((string)$driveBlob->storageKey, $workingDirectory . '/source.pdf');
            return $this->readPdfTextOfWorkingDirectory($workingDirectory, $driveContentIndexSettings, $isMultiTenantMode);
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /**
     * Runs `pdftotext` over `source.pdf` of the working directory and reads its text from stdout as it comes, up to
     * `contentIndex.maxExtractedTextBytes` (there the process is stopped and the text read so far is kept) and of at
     * most `contentIndex.maxExtractedPages` pages (`-l`); stderr is discarded as it is read. A timeout, a failed start
     * or a signal is a failure, never a throw.
     */
    protected function readPdfTextOfWorkingDirectory(string $workingDirectory, DriveContentIndexSettings $driveContentIndexSettings, bool $isMultiTenantMode): DriveDocumentText
    {
        // `-` writes the text to stdout; a form feed after every page tells the pages apart
        $arguments = ['-enc', 'UTF-8', '-q', '-l', (string)$driveContentIndexSettings->maxExtractedPages, 'source.pdf', '-'];
        $maxTextBytes = $driveContentIndexSettings->maxExtractedTextBytes;
        $textBytes = '';
        $errorOutputBytes = 0;
        $isTextCapReached = false;
        $process = null;
        try {
            $process = $this->createPdfToTextProcess($arguments, $workingDirectory, $driveContentIndexSettings->extractionTimeoutSeconds, $isMultiTenantMode);
            $process->start();
            // the iterator clears what it yields: neither stream is kept in the process object
            foreach ($process->getIterator() as $outputType => $outputChunk) {
                if ($outputType === Process::ERR) {
                    $errorOutputBytes += strlen($outputChunk);
                    continue;
                }
                $textBytes .= $outputChunk;
                if (strlen($textBytes) >= $maxTextBytes) {
                    $textBytes = substr($textBytes, 0, $maxTextBytes);
                    $isTextCapReached = true;
                    break;
                }
            }
            if ($isTextCapReached) {
                $process->stop(0);
            } elseif (!$process->isSuccessful()) {
                DDDService::instance()->getLogger()->warning(sprintf(
                    '[CloudDrive] pdftotext ended with exit code %s (%d bytes of error output discarded)',
                    (string)$process->getExitCode(),
                    $errorOutputBytes
                ));
                return DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED);
            }
        } catch (ProcessExceptionInterface $processException) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] pdftotext failed: ' . substr($processException->getMessage(), 0, 300));
            return DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED);
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop(0);
            }
        }
        $pageTexts = explode("\f", static::convertToUtf8($textBytes));
        unset($textBytes);
        if (count($pageTexts) > 1 && trim((string)end($pageTexts)) === '') {
            array_pop($pageTexts);
        }
        return DriveDocumentText::forPages($pageTexts);
    }

    /** The `pdftotext` process (in multi-tenant mode in a sandbox of its own), not started */
    protected function createPdfToTextProcess(array $arguments, string $workingDirectory, int $timeoutSeconds, bool $isMultiTenantMode): Process
    {
        if ($isMultiTenantMode) {
            return IsolatedProcess::createSandboxed($this->getPdfToTextBinary(), $arguments, $workingDirectory, null, $timeoutSeconds)->process;
        }
        return IsolatedProcess::create($this->getPdfToTextBinary(), $arguments, $workingDirectory, $timeoutSeconds);
    }

    /** The binary that reads a PDF's text layer */
    protected function getPdfToTextBinary(): string
    {
        return self::PDF_TO_TEXT_BINARY;
    }

    /** Word, Excel, PowerPoint and OpenDocument through Core's extraction (pure PHP, archive and XML guarded) */
    protected function extractOfficeText(DriveBlob $driveBlob, string $fileName): DriveDocumentText
    {
        $documentTextExtractionService = $this->getCoreDocumentTextExtractionService();
        $bytes = (string)$this->getDriveBlobsService()->getObjectStorage()->getObjectContent((string)$driveBlob->storageKey);
        $documentText = $documentTextExtractionService->extractDocumentText(
            $bytes,
            $fileName,
            $driveBlob->contentType,
            $this->buildCoreDocumentTextExtractionSettings($documentTextExtractionService)
        );
        if (($documentText->failureReason ?? null) !== null) {
            return DriveDocumentText::withoutText(DriveDocumentText::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_EXTRACTION_FAILED);
        }
        return DriveDocumentText::forPages(is_array($documentText->pageTexts ?? null) ? $documentText->pageTexts : []);
    }

    /** Core's `DocumentTextExtractionService` (asked only after `class_exists()` of {@see CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE}) */
    protected function getCoreDocumentTextExtractionService(): object
    {
        return DDDService::instance()->getService(self::CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE);
    }

    /**
     * Core's settings with the drive's own limits: a source up to `contentIndex.maxSourceBytes` (Core's default is
     * lower) and no cache in Core (the drive stores the text itself).
     */
    protected function buildCoreDocumentTextExtractionSettings(object $documentTextExtractionService): object
    {
        $documentTextExtractionSettings = $documentTextExtractionService->getSettings();
        $documentTextExtractionSettings->maxDocumentBytes = DriveContentIndexSettings::fromConfig()->maxSourceBytes;
        $documentTextExtractionSettings->cacheTtlSeconds = 0;
        return $documentTextExtractionSettings;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }
}

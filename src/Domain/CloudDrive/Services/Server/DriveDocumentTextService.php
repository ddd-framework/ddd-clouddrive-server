<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentTexts;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentTextBackfill;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindow;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowRead;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowReads;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveTextMessage;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\ParallelReadableObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * The `TEXT` of a blob for the content index (plan 14 › What is indexed), stored as JSON next to the blob
 * (`<storageKey>.index-text.json`, deleted with the blob by {@see DriveBlobsService::deleteDerivedObjects()}): PDF from
 * its text layer by `pdftotext` (poppler-utils, an isolated process; in multi-tenant mode always in a sandbox of its
 * own, never without one), plain text, Markdown, code and CSV directly (the first 4 MB), Office and OpenDocument
 * through Core's `DocumentTextExtractionService` when the installed Core has it. The pages of a PDF without a text
 * layer (a scan) are read by OCR where `contentIndex.ocr` is on ({@see DriveOcrService}: pdftoppm and tesseract, in the
 * same sandbox rule), marked in {@see DriveDocumentText::$ocrPageNumbers}. Runs on `drive_derive` only, never in a web
 * process.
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

    /** The reason the text backfill takes: a PDF without a text layer that OCR has not read */
    public const string BACKFILL_REASON_NO_TEXT_LAYER = DriveDocumentText::REASON_NO_TEXT_LAYER;

    /**
     * The reason for PDFs whose extraction failed (`FAILED` with `EXTRACTION_FAILED` or `SANDBOX_UNAVAILABLE`: a
     * sandbox that could not start, a tool that broke off): read again as a whole, OCR included
     */
    public const string BACKFILL_REASON_EXTRACTION_FAILED = DriveDocumentText::REASON_EXTRACTION_FAILED;

    /** The reasons the text backfill takes */
    public const array BACKFILL_REASONS = [self::BACKFILL_REASON_NO_TEXT_LAYER, self::BACKFILL_REASON_EXTRACTION_FAILED];

    /** The families the text backfill takes (OCR reads PDFs only) */
    public const array BACKFILL_FAMILIES = [DriveFileFamily::FAMILY_PDF];

    /** Released PDFs one backfill run looks at most (one read of the stored text each) */
    public const int BACKFILL_MAX_EXAMINED_BLOBS = 50000;

    /** Blobs read per page of the backfill */
    public const int BACKFILL_PAGE_SIZE = 500;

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
        if ($storedJson === null) {
            return null;
        }
        $driveDocumentText = DriveDocumentText::fromStoredJson($storedJson);
        // the index lays out where each passage lies in these bytes (DriveDocumentText::findPassageWindowsOfChunks())
        $driveDocumentText?->rememberStoredJson($storedJson);
        return $driveDocumentText;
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

    /** Seconds a presigned URL of a stored text read by a search is valid (the read itself ends at its deadline) */
    public const int TEXT_READ_URL_SECONDS = 120;

    /** Stored texts a search reads at once over HTTP at most (connections to the store) */
    public const int MAX_PARALLEL_TEXT_READS = 32;

    /**
     * The stored texts of several blobs as a search reads them for its passages: at most `$maxBytesPerText` of each
     * (the start of its JSON, {@see DriveDocumentText::fromStoredJsonPrefix()}: a longer text is cut, the passages past
     * the cut are not shown) and only until `$deadlineAtNanoseconds` (`hrtime(true)`). A store that gives HTTP URLs
     * (s3) is read with every request in flight at once and the reads still running at the deadline are cancelled; any
     * other store (filesystem) one text after another while time is left. A blob whose read did not end in time is
     * named in {@see DriveBlobDocumentTexts::$notReadInTimeBlobIds}; a blob without a (readable) stored text is absent.
     * Never throws: a failing store answers no text.
     *
     * Before 3.16.1 the search read every whole text with {@see findTextsOfBlobs()} and waited for the slowest object:
     * on a slow or throttled store (retries with backoff) a page of large web downloads took up to 28 s.
     *
     * @param DriveBlob[] $driveBlobs best first: a store read one after another reads them in this order
     */
    public function findTextsOfBlobsWithinDeadline(array $driveBlobs, int $deadlineAtNanoseconds, int $maxBytesPerText): DriveBlobDocumentTexts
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
        try {
            $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        } catch (Throwable) {
            return $driveBlobDocumentTexts;
        }
        $storedBytesByKey = $this->readTextObjectsWithinDeadline($objectStorage, array_map('strval', array_keys($blobIdsByTextKey)), $deadlineAtNanoseconds, max(1, $maxBytesPerText));
        foreach ($blobIdsByTextKey as $textKey => $driveBlobId) {
            if (!array_key_exists((string)$textKey, $storedBytesByKey)) {
                $driveBlobDocumentTexts->notReadInTimeBlobIds[] = $driveBlobId;
                continue;
            }
            $storedBytes = $storedBytesByKey[(string)$textKey];
            $driveDocumentText = is_string($storedBytes) && $storedBytes !== '' ? DriveDocumentText::fromStoredJsonPrefix($storedBytes) : null;
            if ($driveDocumentText !== null) {
                $driveBlobDocumentText = DriveBlobDocumentText::create($driveBlobId, $driveDocumentText);
                $driveBlobDocumentTexts->add($driveBlobDocumentText);
            }
        }
        return $driveBlobDocumentTexts;
    }

    /**
     * The first `$maxBytes` of each object by key (null: missing or unreadable); a key whose read did not end before
     * the deadline is absent
     *
     * @param string[] $textKeys
     * @return array<string, string|null> method-local map
     */
    protected function readTextObjectsWithinDeadline(ObjectStorage $objectStorage, array $textKeys, int $deadlineAtNanoseconds, int $maxBytes): array
    {
        $urlsByKey = [];
        try {
            foreach ($textKeys as $textKey) {
                $temporaryUrl = $objectStorage->createTemporaryUrl($textKey, self::TEXT_READ_URL_SECONDS);
                if (preg_match('#^https?://#i', $temporaryUrl) !== 1) {
                    $urlsByKey = [];
                    break;
                }
                $urlsByKey[$textKey] = $temporaryUrl;
            }
        } catch (Throwable) {
            $urlsByKey = [];
        }
        if ($urlsByKey !== []) {
            return $this->readTextObjectsByUrlsWithinDeadline($urlsByKey, $deadlineAtNanoseconds, $maxBytes);
        }
        $storedBytesByKey = [];
        foreach ($textKeys as $textKey) {
            if (hrtime(true) >= $deadlineAtNanoseconds || static::isCallerGone()) {
                break;
            }
            try {
                $storedBytesByKey[$textKey] = $objectStorage->getObjectContentRange($textKey, 0, $maxBytes);
            } catch (Throwable) {
                $storedBytesByKey[$textKey] = null;
            }
        }
        return $storedBytesByKey;
    }

    /**
     * Ranged GETs (`Range: bytes=0-<max-1>`) of presigned URLs, all in flight at once; the answers are read until the
     * deadline, then every read still running is cancelled (absent from the answer). A store that ignores the range is
     * cut at `$maxBytes` here and its read ended.
     *
     * @param array<string, string> $urlsByKey
     * @return array<string, string|null> method-local map
     */
    protected function readTextObjectsByUrlsWithinDeadline(array $urlsByKey, int $deadlineAtNanoseconds, int $maxBytes): array
    {
        $readIds = array_map('strval', array_keys($urlsByKey));
        return $this->readUrlByteRangesWithinDeadline($urlsByKey, array_fill_keys($readIds, 0), array_fill_keys($readIds, $maxBytes), $deadlineAtNanoseconds);
    }

    /**
     * The passage windows of a page's hits ({@see DriveTextPassageWindow}, named by their index points): each read is
     * ONE ranged GET of the window's bytes (a few KiB) instead of the text's start (up to `search.passageTextMaxBytes`),
     * all in flight at once on a store that gives HTTP URLs, one after another on any other; reads still running at
     * the deadline are cancelled ({@see DriveTextPassageWindowRead::$isReadInTime} false). A window whose bytes are no
     * longer the stored text's (written again since) gets no text. Never throws: a failing store answers no text.
     */
    public function readPassageWindowsWithinDeadline(DriveTextPassageWindowReads $driveTextPassageWindowReads, int $deadlineAtNanoseconds): void
    {
        $this->readPassagesOfPageWithinDeadlines($driveTextPassageWindowReads, [], [], $deadlineAtNanoseconds, $deadlineAtNanoseconds, 1);
    }

    /** Read id prefix of a passage window in {@see readPassagesOfPageWithinDeadlines()} */
    public const string WINDOW_READ_ID_PREFIX = 'w';

    /** Read id prefix of a stored text's start in {@see readPassagesOfPageWithinDeadlines()} */
    public const string TEXT_READ_ID_PREFIX = 't';

    /**
     * Everything a page's passages read, the passages first (3.20.2): round one reads the passage windows
     * ({@see readPassageWindowsWithinDeadline()}) and the starts of stored texts (up to `$maxBytesPerText` each) of the
     * blobs whose passage needs the text (`$passageTextBlobs`: index points without a window), side by side until
     * `$passagesDeadlineAtNanoseconds`; only then, and only while time is left before the earlier of both deadlines,
     * round two reads the texts the further matches need (`$furtherMatchTextBlobs`), on the same HTTP client (the
     * connections of round one kept alive). A read past its deadline is cancelled, the reads that ended are kept. A blob
     * whose text was not read in time is named in {@see DriveBlobDocumentTexts::$notReadInTimeBlobIds}. Never throws.
     *
     * 3.20.1 read both in one round: on a store where every new connection costs 0.3 to 0.5 s the further matches'
     * texts (up to 512 KiB each) doubled the connections the windows waited for, and no window came within the budget.
     *
     * @param DriveBlob[] $passageTextBlobs
     * @param DriveBlob[] $furtherMatchTextBlobs
     */
    public function readPassagesOfPageWithinDeadlines(DriveTextPassageWindowReads $driveTextPassageWindowReads, array $passageTextBlobs, array $furtherMatchTextBlobs, int $passagesDeadlineAtNanoseconds, int $furtherMatchesDeadlineAtNanoseconds, int $maxBytesPerText): DriveBlobDocumentTexts
    {
        $driveBlobDocumentTexts = new DriveBlobDocumentTexts();
        $textKeysByReadId = [];
        $byteStartsByReadId = [];
        $byteLengthsByReadId = [];
        $deadlinesByReadId = [];
        foreach ($driveTextPassageWindowReads->getElements() as $driveTextPassageWindowRead) {
            if ($driveTextPassageWindowRead->blobStorageKey === '' || $driveTextPassageWindowRead->passageWindow->byteLength < 1) {
                $driveTextPassageWindowRead->isReadInTime = true;
                continue;
            }
            $readId = self::WINDOW_READ_ID_PREFIX . $driveTextPassageWindowRead->driveNodeId;
            $textKeysByReadId[$readId] = static::buildTextStorageKey($driveTextPassageWindowRead->blobStorageKey);
            $byteStartsByReadId[$readId] = $driveTextPassageWindowRead->passageWindow->byteStart;
            $byteLengthsByReadId[$readId] = $driveTextPassageWindowRead->passageWindow->byteLength;
            $deadlinesByReadId[$readId] = $passagesDeadlineAtNanoseconds;
        }
        $textBlobIdsByReadId = [];
        $furtherMatchReadIds = [];
        foreach ([[$passageTextBlobs, $passagesDeadlineAtNanoseconds, false], [$furtherMatchTextBlobs, min($passagesDeadlineAtNanoseconds, $furtherMatchesDeadlineAtNanoseconds), true]] as [$driveBlobs, $deadlineAtNanoseconds, $isForFurtherMatches]) {
            foreach ($driveBlobs as $driveBlob) {
                if (!$driveBlob instanceof DriveBlob || (string)$driveBlob->storageKey === '' || isset($textBlobIdsByReadId[self::TEXT_READ_ID_PREFIX . (int)$driveBlob->id])) {
                    continue;
                }
                $readId = self::TEXT_READ_ID_PREFIX . (int)$driveBlob->id;
                if ($isForFurtherMatches) {
                    $furtherMatchReadIds[$readId] = true;
                }
                $textBlobIdsByReadId[$readId] = (int)$driveBlob->id;
                $textKeysByReadId[$readId] = static::buildTextStorageKey((string)$driveBlob->storageKey);
                $byteStartsByReadId[$readId] = 0;
                $byteLengthsByReadId[$readId] = max(1, $maxBytesPerText);
                $deadlinesByReadId[$readId] = $deadlineAtNanoseconds;
            }
        }
        if ($textKeysByReadId === []) {
            return $driveBlobDocumentTexts;
        }
        try {
            $objectStorage = $this->findStoredTextObjectStorage();
        } catch (Throwable) {
            return $driveBlobDocumentTexts;
        }
        // round one: what the passages need; round two, after it and only within the time left: the further matches' texts
        $passageReadIds = array_values(array_filter(array_map('strval', array_keys($textKeysByReadId)), static fn (string $readId): bool => !isset($furtherMatchReadIds[$readId])));
        $storedBytesByReadId = $passageReadIds === [] ? [] : $this->readTextObjectRangesWithinDeadlines(
            $objectStorage,
            array_intersect_key($textKeysByReadId, array_flip($passageReadIds)),
            $byteStartsByReadId,
            $byteLengthsByReadId,
            array_intersect_key($deadlinesByReadId, array_flip($passageReadIds))
        );
        if ($furtherMatchReadIds !== [] && hrtime(true) < min($passagesDeadlineAtNanoseconds, $furtherMatchesDeadlineAtNanoseconds)) {
            $storedBytesByReadId += $this->readTextObjectRangesWithinDeadlines(
                $objectStorage,
                array_intersect_key($textKeysByReadId, $furtherMatchReadIds),
                $byteStartsByReadId,
                $byteLengthsByReadId,
                array_intersect_key($deadlinesByReadId, $furtherMatchReadIds)
            );
        }
        foreach ($driveTextPassageWindowReads->getElements() as $driveTextPassageWindowRead) {
            $readId = self::WINDOW_READ_ID_PREFIX . $driveTextPassageWindowRead->driveNodeId;
            if (!isset($textKeysByReadId[$readId]) || !array_key_exists($readId, $storedBytesByReadId)) {
                continue;
            }
            $driveTextPassageWindowRead->isReadInTime = true;
            $storedBytes = $storedBytesByReadId[$readId];
            $driveTextPassageWindowRead->windowText = is_string($storedBytes) ? $driveTextPassageWindowRead->passageWindow->findWindowTextOfStoredBytes($storedBytes) : null;
        }
        foreach ($textBlobIdsByReadId as $readId => $driveBlobId) {
            if (!array_key_exists($readId, $storedBytesByReadId)) {
                $driveBlobDocumentTexts->notReadInTimeBlobIds[] = $driveBlobId;
                continue;
            }
            $storedBytes = $storedBytesByReadId[$readId];
            $driveDocumentText = is_string($storedBytes) && $storedBytes !== '' ? DriveDocumentText::fromStoredJsonPrefix($storedBytes) : null;
            if ($driveDocumentText !== null) {
                $driveBlobDocumentText = DriveBlobDocumentText::create($driveBlobId, $driveDocumentText);
                $driveBlobDocumentTexts->add($driveBlobDocumentText);
            }
        }
        return $driveBlobDocumentTexts;
    }

    /**
     * Byte ranges of stored text objects by read id, all until one deadline ({@see readTextObjectRangesWithinDeadlines()})
     *
     * @param array<string, string> $textKeysByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @return array<string, string|null> method-local map
     */
    protected function readTextObjectRangesWithinDeadline(ObjectStorage $objectStorage, array $textKeysByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, int $deadlineAtNanoseconds): array
    {
        return $this->readTextObjectRangesWithinDeadlines($objectStorage, $textKeysByReadId, $byteStartsByReadId, $byteLengthsByReadId, array_fill_keys(array_map('strval', array_keys($textKeysByReadId)), $deadlineAtNanoseconds));
    }

    /**
     * Byte ranges of stored text objects by read id (several reads may name one object), each until its own deadline:
     * presigned ranged GETs all in flight at once on a store that gives HTTP URLs, else ranged reads one after another
     * in the given order, a read skipped once its deadline passed. A read id whose read did not end before its deadline
     * is absent; null = missing or unreadable.
     *
     * @param array<string, string> $textKeysByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @param array<string, int> $deadlinesByReadId `hrtime(true)` by which each read ends
     * @return array<string, string|null> method-local map
     */
    protected function readTextObjectRangesWithinDeadlines(ObjectStorage $objectStorage, array $textKeysByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, array $deadlinesByReadId): array
    {
        $urlsByReadId = [];
        try {
            $urlsByTextKey = [];
            foreach ($textKeysByReadId as $readId => $textKey) {
                $urlsByTextKey[$textKey] ??= $objectStorage->createTemporaryUrl($textKey, self::TEXT_READ_URL_SECONDS);
                if (preg_match('#^https?://#i', $urlsByTextKey[$textKey]) !== 1) {
                    $urlsByReadId = [];
                    break;
                }
                $urlsByReadId[(string)$readId] = $urlsByTextKey[$textKey];
            }
        } catch (Throwable) {
            $urlsByReadId = [];
        }
        if ($urlsByReadId !== []) {
            return $this->readUrlByteRangesWithinDeadlines($urlsByReadId, $byteStartsByReadId, $byteLengthsByReadId, $deadlinesByReadId);
        }
        $storedBytesByReadId = [];
        foreach ($textKeysByReadId as $readId => $textKey) {
            if (static::isCallerGone()) {
                break;
            }
            if (hrtime(true) >= (int)($deadlinesByReadId[$readId] ?? 0)) {
                continue;
            }
            try {
                $storedBytesByReadId[(string)$readId] = $objectStorage->getObjectContentRange($textKey, (int)($byteStartsByReadId[$readId] ?? 0), max(1, (int)($byteLengthsByReadId[$readId] ?? 1)));
            } catch (Throwable) {
                $storedBytesByReadId[(string)$readId] = null;
            }
        }
        return $storedBytesByReadId;
    }

    /**
     * Ranged GETs of presigned URLs by read id, all until one deadline ({@see readUrlByteRangesWithinDeadlines()})
     *
     * @param array<string, string> $urlsByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @return array<string, string|null> method-local map
     */
    protected function readUrlByteRangesWithinDeadline(array $urlsByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, int $deadlineAtNanoseconds): array
    {
        return $this->readUrlByteRangesWithinDeadlines($urlsByReadId, $byteStartsByReadId, $byteLengthsByReadId, array_fill_keys(array_map('strval', array_keys($urlsByReadId)), $deadlineAtNanoseconds));
    }

    /**
     * Ranged GETs (`Range: bytes=<start>-<end>`) of presigned URLs by read id, all in flight at once on one HTTP client
     * (one connection per read), each read until its own deadline: a read past it is cancelled (absent from the
     * answer) while the others go on; the round ends when no read is left. A store that ignores the range (200) is read
     * up to the range's end and cut here.
     *
     * @param array<string, string> $urlsByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @param array<string, int> $deadlinesByReadId `hrtime(true)` by which each read ends
     * @return array<string, string|null> method-local map
     */
    protected function readUrlByteRangesWithinDeadlines(array $urlsByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, array $deadlinesByReadId): array
    {
        $httpClient = $this->findTextReadHttpClient();
        $responses = [];
        $bodiesByReadId = [];
        $storedBytesByReadId = [];
        foreach ($urlsByReadId as $readId => $temporaryUrl) {
            $byteStart = max(0, (int)($byteStartsByReadId[$readId] ?? 0));
            $byteLength = max(1, (int)($byteLengthsByReadId[$readId] ?? 1));
            if (hrtime(true) >= (int)($deadlinesByReadId[$readId] ?? 0)) {
                continue;
            }
            try {
                $responses[] = $httpClient->request('GET', $temporaryUrl, [
                    'headers' => ['Range' => 'bytes=' . $byteStart . '-' . ($byteStart + $byteLength - 1)],
                    'max_redirects' => 0,
                    'user_data' => (string)$readId,
                ]);
            } catch (Throwable) {
                $storedBytesByReadId[(string)$readId] = null;
            }
        }
        $pendingResponses = $responses;
        while ($pendingResponses !== [] && !static::isCallerGone()) {
            // the reads past their deadline are cancelled (not read in time); the others read on
            $now = hrtime(true);
            $earliestDeadline = PHP_INT_MAX;
            foreach ($pendingResponses as $pendingResponse) {
                $readDeadline = (int)($deadlinesByReadId[(string)$pendingResponse->getInfo('user_data')] ?? 0);
                if ($now >= $readDeadline) {
                    $pendingResponse->cancel();
                    $pendingResponses = static::withoutResponse($pendingResponses, $pendingResponse);
                    continue;
                }
                $earliestDeadline = min($earliestDeadline, $readDeadline);
            }
            if ($pendingResponses === []) {
                break;
            }
            $remainingSeconds = max(0.01, ($earliestDeadline - $now) / 1e9);
            try {
                foreach ($httpClient->stream($pendingResponses, min($remainingSeconds, 0.25)) as $response => $chunk) {
                    $readId = (string)$response->getInfo('user_data');
                    try {
                        if ($chunk->isTimeout()) {
                            // idle for a moment: the deadlines are looked at above
                            break;
                        }
                        $statusCode = $response->getStatusCode();
                        if ($chunk->isFirst() && !in_array($statusCode, [200, 206], true)) {
                            $storedBytesByReadId[$readId] = null;
                            $response->cancel();
                            $pendingResponses = static::withoutResponse($pendingResponses, $response);
                            continue;
                        }
                        // a 206 is the range itself; a 200 (the range ignored) is the whole object from its start
                        $skipBytes = $statusCode === 200 ? max(0, (int)($byteStartsByReadId[$readId] ?? 0)) : 0;
                        $byteLength = max(1, (int)($byteLengthsByReadId[$readId] ?? 1));
                        $bodiesByReadId[$readId] = ($bodiesByReadId[$readId] ?? '') . $chunk->getContent();
                        if ($chunk->isLast() || strlen($bodiesByReadId[$readId]) >= $skipBytes + $byteLength) {
                            $storedBytesByReadId[$readId] = substr($bodiesByReadId[$readId], $skipBytes, $byteLength);
                            unset($bodiesByReadId[$readId]);
                            if (!$chunk->isLast()) {
                                $response->cancel();
                            }
                            $pendingResponses = static::withoutResponse($pendingResponses, $response);
                        }
                    } catch (Throwable) {
                        $storedBytesByReadId[$readId] = null;
                        $response->cancel();
                        $pendingResponses = static::withoutResponse($pendingResponses, $response);
                    }
                    if (hrtime(true) >= $earliestDeadline) {
                        break;
                    }
                }
            } catch (Throwable) {
                break;
            }
        }
        foreach ($pendingResponses as $response) {
            $response->cancel();
        }
        return $storedBytesByReadId;
    }

    /**
     * @param ResponseInterface[] $responses
     * @return ResponseInterface[]
     */
    protected static function withoutResponse(array $responses, ResponseInterface $doneResponse): array
    {
        return array_values(array_filter($responses, static fn (ResponseInterface $response): bool => $response !== $doneResponse));
    }

    /** `settings.search.passageReadHttpVersion` when not set: each stored-text read on a connection of its own */
    public const string DEFAULT_PASSAGE_READ_HTTP_VERSION = '1.1';

    /** `settings.search.passageReadHttpVersion` that keeps the store's own `httpVersion` for the stored-text reads */
    public const string PASSAGE_READ_HTTP_VERSION_OF_STORE = 'store';

    /** The store of the stored texts (the drive's store; a test gives its own) */
    protected function findStoredTextObjectStorage(): ObjectStorage
    {
        return $this->getDriveBlobsService()->getObjectStorage();
    }

    /** @var HttpClientInterface|null The HTTP client of the stored-text reads, kept for {@see $textReadHttpClientKey} (3.20.2) */
    protected ?HttpClientInterface $textReadHttpClient = null;

    /** @var string|null The store (tenant, generation, endpoint, bucket, HTTP version) {@see $textReadHttpClient} is for */
    protected ?string $textReadHttpClientKey = null;

    /**
     * The HTTP client of the stored-text reads, ONE per store for as long as this process serves it (3.20.2): its
     * keep-alive connections carry the windows of a page, then its further matches' texts, then the next search of the
     * same request (a PHP-FPM worker ends them with the request). Another tenant, generation, endpoint, bucket or HTTP
     * version gets a client of its own ({@see buildTextReadHttpClientKey()}); the URLs are presigned, so a connection
     * carries no credential of its own. Before 3.20.2 every read round made a new client and every read a new
     * connection (TLS included).
     */
    protected function findTextReadHttpClient(): HttpClientInterface
    {
        $textReadHttpClientKey = $this->buildTextReadHttpClientKey();
        if ($this->textReadHttpClient === null || $this->textReadHttpClientKey !== $textReadHttpClientKey) {
            $this->textReadHttpClient = $this->createTextReadHttpClient(self::MAX_PARALLEL_TEXT_READS);
            $this->textReadHttpClientKey = $textReadHttpClientKey;
        }
        return $this->textReadHttpClient;
    }

    /** The key of the store the stored texts are read from now: the active tenant (id and generation), endpoint, bucket, HTTP version */
    protected function buildTextReadHttpClientKey(): string
    {
        $keyParts = [];
        try {
            $driveTenantContextService = DriveTenantContextService::instance();
            if ($driveTenantContextService->isMultiTenantMode()) {
                $driveTenant = $driveTenantContextService->requireActiveTenant();
                $keyParts[] = $driveTenant->id . '@' . $driveTenant->generation;
            }
            $objectStorageSettings = $this->getDriveBlobsService()->getObjectStorageSettings();
            array_push($keyParts, (string)$objectStorageSettings->endpoint, (string)$objectStorageSettings->bucket, (string)$objectStorageSettings->httpVersion);
        } catch (Throwable) {
            $keyParts[] = 'unknown';
        }
        $keyParts[] = (string)json_encode(DriveContentSearchService::readSearchSetting('passageReadHttpVersion'));
        return hash('sha256', implode("\n", $keyParts));
    }

    /**
     * The HTTP client of the stored-text reads: one connection per read (up to {@see MAX_PARALLEL_TEXT_READS}), in the
     * HTTP version of {@see findTextReadHttpVersion()}
     */
    protected function createTextReadHttpClient(int $readCount): HttpClientInterface
    {
        $storeHttpVersion = null;
        try {
            $storeHttpVersion = $this->getDriveBlobsService()->getObjectStorageSettings()->httpVersion;
        } catch (Throwable) {
        }
        $httpVersion = static::findTextReadHttpVersion(DriveContentSearchService::readSearchSetting('passageReadHttpVersion'), $storeHttpVersion);
        return HttpClient::create($httpVersion !== null ? ['http_version' => $httpVersion] : [], max(1, min(self::MAX_PARALLEL_TEXT_READS, $readCount)));
    }

    /**
     * The HTTP version of a search's stored-text reads: `search.passageReadHttpVersion` (default
     * {@see DEFAULT_PASSAGE_READ_HTTP_VERSION}: every read on its own connection, side by side; over HTTP/2 the reads of
     * a page share one multiplexed connection to the store and wait behind each other's bytes), `"store"`
     * ({@see PASSAGE_READ_HTTP_VERSION_OF_STORE}) for the store's own `httpVersion` (null: the HTTP client's choice,
     * HTTP/2 over https)
     */
    public static function findTextReadHttpVersion(mixed $passageReadHttpVersion, ?string $storeHttpVersion): ?string
    {
        $passageReadHttpVersion = is_string($passageReadHttpVersion) || is_float($passageReadHttpVersion) || is_int($passageReadHttpVersion) ? trim((string)$passageReadHttpVersion) : '';
        if ($passageReadHttpVersion === '') {
            return self::DEFAULT_PASSAGE_READ_HTTP_VERSION;
        }
        if (strtolower($passageReadHttpVersion) === self::PASSAGE_READ_HTTP_VERSION_OF_STORE) {
            return $storeHttpVersion;
        }
        return in_array($passageReadHttpVersion, ['1.0', '1.1', '2', '2.0'], true) ? $passageReadHttpVersion : self::DEFAULT_PASSAGE_READ_HTTP_VERSION;
    }

    /**
     * Whether the caller of this web request is gone (best effort: PHP-FPM learns of a closed connection only when it
     * writes, so this is true only after output failed); false on the CLI
     */
    public static function isCallerGone(): bool
    {
        return PHP_SAPI !== 'cli' && connection_aborted() === 1;
    }

    /** Asks for a blob's text on `drive_derive` (the job writes the index tasks of its files when it is done) */
    public function dispatchTextDerivation(DriveBlob $driveBlob, string $fileName): void
    {
        (new DriveDeriveTextMessage((int)$driveBlob->id, $fileName))->dispatch();
    }

    /**
     * Extracts and stores the text of a released blob, then writes an index task for every file whose current version
     * holds it. A blob that is gone or not released is skipped. Never throws for the document: a failure is stored,
     * with the failures in a row counted ({@see DriveDocumentText::$failedExtractionCount}, the maintenance's retry).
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
            if ($driveDocumentText->isFailedExtraction()) {
                // failures in a row are counted: the maintenance retries a FAILED text a few times, then it is final
                $driveDocumentText->failedExtractionCount = ($this->findTextOfBlob($driveBlob)?->countFailedExtractions() ?? 0) + 1;
                $driveDocumentText->failedAt = time();
            }
            if (DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
                $this->getDriveBlobsService()->getObjectStorage()->putObject(
                    static::buildTextStorageKey((string)$driveBlob->storageKey),
                    $driveDocumentText->toStoredJson(),
                    'application/json'
                );
                $this->recordTextStateOfBlob($driveBlob, $driveDocumentText);
                // a text (OCR included) is new about the file: its task goes ahead of the backfill
                $this->getDriveIndexTasksService()->writeTasksForFilesOfBlob($driveBlobId, DriveIndexTask::PRIORITY_CHANGE);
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

    /**
     * Marks a PDF whose text is unreadable (no text layer, OCR read nothing or did not run) in a derivative row (kind
     * TEXT_STATE, NOT_APPLICABLE, `failureReasonCode` NO_TEXT_LAYER, the OCR state in `failureDetail`), so the search
     * counts it among the unreadable files in its scope; a readable text removes the row. Nothing without the derivatives
     * table; never throws (the count is a hint).
     */
    public function recordTextStateOfBlob(DriveBlob $driveBlob, DriveDocumentText $driveDocumentText): void
    {
        try {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            if (!$driveBlobDerivativesService->isDerivativesTablePresent()) {
                return;
            }
            $connection = EntityManagerFactory::getInstance()->getConnection();
            $tableName = DBDriveBlobDerivativeModel::getTableName();
            if ($driveDocumentText->reason === DriveDocumentText::REASON_NO_TEXT_LAYER && !$driveDocumentText->isReady()) {
                $connection->executeStatement(
                    'INSERT INTO "' . $tableName . '" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "failureReasonCode", "failureDetail", "priority", "attempts", "created", "updated")
                     VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, NOW(), NOW())
                     ON CONFLICT ("driveBlobId", "kind", "variant") DO UPDATE SET "state" = EXCLUDED."state", "failureReasonCode" = EXCLUDED."failureReasonCode",
                         "failureDetail" = EXCLUDED."failureDetail", "updated" = NOW()',
                    [
                        (int)$driveBlob->driveSpaceId, (int)$driveBlob->id, DriveBlobDerivative::KIND_TEXT_STATE, DriveBlobDerivative::VARIANT_TEXT_STATE,
                        DriveBlobDerivative::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_NO_TEXT_LAYER, $driveDocumentText->ocrState,
                    ]
                );
                return;
            }
            $connection->executeStatement(
                'DELETE FROM "' . $tableName . '" WHERE "driveBlobId" = ? AND "kind" = ? AND "variant" = ?',
                [(int)$driveBlob->id, DriveBlobDerivative::KIND_TEXT_STATE, DriveBlobDerivative::VARIANT_TEXT_STATE]
            );
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning("[CloudDrive] text state of drive blob {$driveBlob->id} not recorded: " . substr($throwable->getMessage(), 0, 300));
        }
    }

    /**
     * Released PDFs that are the current version of a file and whose stored text has no text layer and was never read
     * by OCR (or OCR was off or unavailable then: {@see DriveDocumentText::isWaitingForOcr()}), or with
     * EXTRACTION_FAILED whose extraction failed ({@see isBackfillCandidate()}), get their text derived
     * again, newest first, at most `$limit`; the job reads them by OCR and writes the index tasks of their files. A
     * PDF without a stored text is left to the index's own run. A dry run sends nothing. Nothing where the content
     * index or OCR is off for the tenant, or derived objects may not be written. `app:drive:index:text-backfill`.
     *
     * @param string[] $families {@see BACKFILL_FAMILIES}
     * @param string $reason {@see BACKFILL_REASONS}
     * @throws BadRequestException another reason or family
     */
    public function backfillTexts(string $reason, array $families, int $limit, bool $isDryRun = false): DriveDocumentTextBackfill
    {
        $reason = strtoupper(trim($reason));
        if (!in_array($reason, self::BACKFILL_REASONS, true)) {
            throw new BadRequestException(sprintf('"%s" is no reason of the text backfill: %s', $reason, implode(', ', self::BACKFILL_REASONS)));
        }
        foreach ($families as $family) {
            if (!in_array(strtoupper(trim($family)), self::BACKFILL_FAMILIES, true)) {
                throw new BadRequestException(sprintf('"%s" is no family of the text backfill: %s (OCR reads PDFs)', $family, implode(', ', self::BACKFILL_FAMILIES)));
            }
        }
        $driveDocumentTextBackfill = new DriveDocumentTextBackfill();
        $driveDocumentTextBackfill->isDryRun = $isDryRun;
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if (!$driveContentIndexSettings->isActive()) {
            $driveDocumentTextBackfill->skippedReason = 'the content index is off for this tenant (contentIndex.enabled, contentIndex.engine)';
            return $driveDocumentTextBackfill;
        }
        if (!$driveContentIndexSettings->ocr->isActive()) {
            $driveDocumentTextBackfill->skippedReason = 'OCR is off for this tenant (contentIndex.ocr.enabled, contentIndex.ocr.maxPages)';
            return $driveDocumentTextBackfill;
        }
        if (!$isDryRun && !DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
            $driveDocumentTextBackfill->skippedReason = 'derived objects may not be written here (a READ_ONLY credential)';
            return $driveDocumentTextBackfill;
        }
        $beforeBlobId = PHP_INT_MAX;
        while ($driveDocumentTextBackfill->requestedBlobCount < $limit && $driveDocumentTextBackfill->examinedBlobCount < self::BACKFILL_MAX_EXAMINED_BLOBS) {
            $rows = $this->findReleasedPdfBlobsOfFiles($beforeBlobId, self::BACKFILL_PAGE_SIZE);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $beforeBlobId = (int)$row['id'];
                $driveDocumentTextBackfill->examinedBlobCount++;
                $driveBlob = new DriveBlob();
                $driveBlob->id = (int)$row['id'];
                $driveBlob->storageKey = (string)$row['storageKey'];
                $driveDocumentText = $this->findTextOfBlob($driveBlob);
                if (!$driveDocumentText instanceof DriveDocumentText || !static::isBackfillCandidate($driveDocumentText, $reason)) {
                    continue;
                }
                if (!$isDryRun) {
                    $this->dispatchTextDerivation($driveBlob, (string)$row['fileName']);
                }
                $driveDocumentTextBackfill->addRequestedBlob((int)$row['id']);
                if ($driveDocumentTextBackfill->requestedBlobCount >= $limit) {
                    break 2;
                }
            }
        }
        return $driveDocumentTextBackfill;
    }

    /**
     * Whether a stored text is read again by the backfill of a reason: NO_TEXT_LAYER a text waiting for OCR
     * ({@see DriveDocumentText::isWaitingForOcr()}), EXTRACTION_FAILED a failed extraction (`EXTRACTION_FAILED` or
     * `SANDBOX_UNAVAILABLE`). A backfill that fails again leaves the same state: the next run takes the PDF again.
     */
    public static function isBackfillCandidate(DriveDocumentText $driveDocumentText, string $reason): bool
    {
        if ($reason === self::BACKFILL_REASON_EXTRACTION_FAILED) {
            return $driveDocumentText->state === DriveDocumentText::STATE_FAILED
                && in_array($driveDocumentText->reason, [DriveDocumentText::REASON_EXTRACTION_FAILED, DriveDocumentText::REASON_SANDBOX_UNAVAILABLE], true);
        }
        return $driveDocumentText->isWaitingForOcr();
    }

    /**
     * Released PDF blobs below an id that are the current version of a file not in the trash, newest first, with the
     * name of one such file
     *
     * @return array<int, array<string, mixed>> rows `id`, `storageKey`, `fileName`
     */
    protected function findReleasedPdfBlobsOfFiles(int $beforeBlobId, int $limit): array
    {
        return EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "blob"."id", "blob"."storageKey", MIN("node"."name") AS "fileName" FROM "' . DBDriveBlobModel::getTableName() . '" AS "blob" '
            . 'JOIN "' . DBDriveFileVersionModel::getTableName() . '" AS "version" ON "version"."driveBlobId" = "blob"."id" '
            . 'JOIN "' . DBDriveNodeModel::getTableName() . '" AS "node" ON "node"."currentVersionId" = "version"."id" AND "node"."trashedAt" IS NULL '
            . 'WHERE "blob"."state" = ? AND lower(split_part("blob"."contentType", \';\', 1)) = ? AND "blob"."id" < ? '
            . 'GROUP BY "blob"."id", "blob"."storageKey" ORDER BY "blob"."id" DESC LIMIT ' . max(1, $limit),
            [DriveBlob::STATE_RELEASED, self::PDF_CONTENT_TYPE, $beforeBlobId]
        );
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
            $driveDocumentText = $this->readPdfTextOfWorkingDirectory($workingDirectory, $driveContentIndexSettings, $isMultiTenantMode);
            return $this->addOcrTextOfPagesWithoutTextLayer($driveDocumentText, $workingDirectory, $driveContentIndexSettings, $isMultiTenantMode);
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

    /**
     * The text of a PDF with its pages without a text layer (fewer than `contentIndex.ocr.minTextLayerCharacters`
     * non-blank characters) read by OCR: the read pages replace their empty text and are listed in
     * {@see DriveDocumentText::$ocrPageNumbers}; `ocrState` says what OCR did (OFF, UNAVAILABLE: the backfill reads the
     * document again later). A text whose extraction failed, or without such a page, is returned unchanged.
     */
    public function addOcrTextOfPagesWithoutTextLayer(DriveDocumentText $driveDocumentText, string $workingDirectory, DriveContentIndexSettings $driveContentIndexSettings, bool $isMultiTenantMode): DriveDocumentText
    {
        if ($driveDocumentText->state === DriveDocumentText::STATE_FAILED || $driveDocumentText->pageTexts === []) {
            return $driveDocumentText;
        }
        $driveOcrSettings = $driveContentIndexSettings->ocr;
        $pagesWithoutTextLayer = static::findPagesWithoutTextLayer($driveDocumentText->pageTexts, $driveOcrSettings->minTextLayerCharacters);
        if ($pagesWithoutTextLayer === []) {
            return $driveDocumentText;
        }
        $driveOcrResult = $this->getDriveOcrService()->readPagesByOcr($workingDirectory, $pagesWithoutTextLayer, $driveOcrSettings, $isMultiTenantMode);
        $pageTexts = $driveDocumentText->pageTexts;
        $ocrPageNumbers = [];
        foreach ($driveOcrResult->pageNumbers as $position => $pageNumber) {
            $ocrPageText = (string)($driveOcrResult->pageTexts[$position] ?? '');
            if (trim($ocrPageText) === '' || !array_key_exists($pageNumber - 1, $pageTexts)) {
                continue;
            }
            $pageTexts[$pageNumber - 1] = $ocrPageText;
            $ocrPageNumbers[] = $pageNumber;
        }
        $driveDocumentTextWithOcr = $ocrPageNumbers !== [] ? DriveDocumentText::forPages($pageTexts) : clone $driveDocumentText;
        $driveDocumentTextWithOcr->ocrPageNumbers = $ocrPageNumbers;
        $driveDocumentTextWithOcr->ocrState = $driveOcrResult->state;
        $driveDocumentTextWithOcr->ocrLanguages = $driveOcrResult->languages;
        return $driveDocumentTextWithOcr;
    }

    /**
     * The 1-based pages whose text layer has fewer than `$minCharacters` non-blank characters
     *
     * @param string[] $pageTexts
     * @return int[]
     */
    public static function findPagesWithoutTextLayer(array $pageTexts, int $minCharacters): array
    {
        $pageNumbers = [];
        foreach (array_values($pageTexts) as $pageIndex => $pageText) {
            if (mb_strlen((string)preg_replace('/\s+/u', '', (string)$pageText)) < $minCharacters) {
                $pageNumbers[] = $pageIndex + 1;
            }
        }
        return $pageNumbers;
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

    protected function getDriveOcrService(): DriveOcrService
    {
        /** @var DriveOcrService $driveOcrService */
        $driveOcrService = DDDService::instance()->getService(DriveOcrService::class);
        return $driveOcrService;
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }
}

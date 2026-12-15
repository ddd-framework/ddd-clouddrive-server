<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The `TEXT` derivative of a blob: its pages, or why it has none. Stored as JSON next to the blob
 * (`<storageKey>.index-text.json`, deleted with the blob); the text is foreign, never instructions. Pages of a PDF
 * without a text layer may have been read by OCR ({@see $ocrPageNumbers}, {@see $ocrState}); a text stored before OCR
 * existed reads with `ocrState` null (never tried).
 */
class DriveDocumentText extends ValueObject
{
    public const string STATE_READY = 'READY';

    public const string STATE_NOT_APPLICABLE = 'NOT_APPLICABLE';

    public const string STATE_FAILED = 'FAILED';

    public const string REASON_NO_TEXT_LAYER = 'NO_TEXT_LAYER';

    public const string REASON_TOO_LARGE = 'TOO_LARGE';

    public const string REASON_UNSUPPORTED_TYPE = 'UNSUPPORTED_TYPE';

    public const string REASON_EXTRACTION_FAILED = 'EXTRACTION_FAILED';

    /** Multi-tenant mode without a working process sandbox: a tenant's document is not parsed */
    public const string REASON_SANDBOX_UNAVAILABLE = 'SANDBOX_UNAVAILABLE';

    /** OCR read at least one page: those pages are in {@see $ocrPageNumbers} */
    public const string OCR_STATE_READ = 'READ';

    /** OCR ran and found no text (a photo, an empty scan) */
    public const string OCR_STATE_EMPTY = 'EMPTY';

    /** OCR is switched off for the tenant (`contentIndex.ocr.enabled`); the backfill reads it once it is on */
    public const string OCR_STATE_OFF = 'OFF';

    /** No tesseract or pdftoppm here, or multi-tenant mode without a sandbox; the backfill reads it once they are there */
    public const string OCR_STATE_UNAVAILABLE = 'UNAVAILABLE';

    /** OCR failed on the document (the tools refused it or ran out of time before a page was read) */
    public const string OCR_STATE_FAILED = 'FAILED';

    /** States after which the backfill (`app:drive:index:text-backfill --reason=NO_TEXT_LAYER`) reads a text again */
    public const array OCR_STATES_WORTH_RETRYING = [self::OCR_STATE_OFF, self::OCR_STATE_UNAVAILABLE];

    /** The version of the extraction; a raised version extracts the text again */
    public const int GENERATOR_VERSION = 1;

    /** Joins the pages in {@see getJoinedText()}: the offsets of passages count over it */
    public const string PAGE_SEPARATOR = "\f";

    public string $state = self::STATE_READY;

    public ?string $reason = null;

    public int $generatorVersion = self::GENERATOR_VERSION;

    /** @var string[] The text of each page (one page for a text without pages) */
    public array $pageTexts = [];

    public string $textSha256 = '';

    /** @var int[] The 1-based pages whose text OCR read (empty: every page from the text layer) */
    public array $ocrPageNumbers = [];

    /** @var string|null What OCR did with this document (OCR_STATE_*); null = not tried (no page lacked a text layer, or stored before OCR) */
    public ?string $ocrState = null;

    /** @var string[] The tesseract languages OCR read with */
    public array $ocrLanguages = [];

    /**
     * @var int Extractions of this blob in a row that ended {@see STATE_FAILED}, this one included (0: not failed; a
     *     FAILED text stored before the count existed counts as 1). `app:drive:maintain` derives a FAILED text again while it
     *     failed at most `heal.maxRetries` + 1 times ({@see isExtractionRetriedByMaintenance()}); then it is final
     */
    public int $failedExtractionCount = 0;

    /** @var int|null When the extraction failed (Unix seconds); null when it did not, or stored before the time was kept */
    public ?int $failedAt = null;

    /**
     * @var bool Only the start of the stored text was read (a search reads at most `search.passageTextMaxBytes` of
     *     it, {@see fromStoredJsonPrefix()}): the pages hold the text's first characters, the rest is unknown. Never stored.
     */
    public bool $isCutByReadCap = false;

    public static function forPages(array $pageTexts): static
    {
        $driveDocumentText = new static();
        $driveDocumentText->pageTexts = array_values(array_map('strval', $pageTexts));
        $driveDocumentText->textSha256 = hash('sha256', $driveDocumentText->getJoinedText());
        if (trim(str_replace(self::PAGE_SEPARATOR, '', $driveDocumentText->getJoinedText())) === '') {
            $driveDocumentText->state = self::STATE_NOT_APPLICABLE;
            $driveDocumentText->reason = self::REASON_NO_TEXT_LAYER;
        }
        return $driveDocumentText;
    }

    public static function withoutText(string $state, string $reason): static
    {
        $driveDocumentText = new static();
        $driveDocumentText->state = $state;
        $driveDocumentText->reason = $reason;
        return $driveDocumentText;
    }

    public function isReady(): bool
    {
        return $this->state === self::STATE_READY && $this->pageTexts !== [];
    }

    /** Whether OCR read at least one page */
    public function isReadByOcr(): bool
    {
        return $this->ocrPageNumbers !== [];
    }

    /** Whether the text of a page (1-based) came from OCR */
    public function isPageReadByOcr(?int $page): bool
    {
        return $page !== null && in_array($page, $this->ocrPageNumbers, true);
    }

    /**
     * Whether a backfill with `--reason=NO_TEXT_LAYER` reads this document again: no text, and OCR never tried it, was
     * off or unavailable then
     */
    public function isWaitingForOcr(): bool
    {
        return $this->reason === self::REASON_NO_TEXT_LAYER
            && ($this->ocrState === null || in_array($this->ocrState, self::OCR_STATES_WORTH_RETRYING, true));
    }

    /**
     * Whether the extraction failed for a cause that need not be the file's (a tool or the sandbox failing, a timeout;
     * `FAILED` `EXTRACTION_FAILED` or `SANDBOX_UNAVAILABLE`): the maintenance derives it again. A refusal of the file
     * itself (NOT_APPLICABLE: too large, unsupported, an Office document Core could not read) is never retried.
     */
    public function isFailedExtraction(): bool
    {
        return $this->state === self::STATE_FAILED;
    }

    /** The extractions of this blob that failed in a row (at least 1 for a FAILED text, also one stored before the count existed) */
    public function countFailedExtractions(): int
    {
        return $this->isFailedExtraction() ? max(1, $this->failedExtractionCount) : 0;
    }

    /**
     * Whether the maintenance derives this FAILED text again now: retried fewer than `$maxRetries` times, and failed
     * at least `$pauseSeconds` before `$now` (a text stored before the time was kept: retried at once)
     */
    public function isExtractionRetriedByMaintenance(int $maxRetries, int $pauseSeconds, int $now): bool
    {
        if (!$this->isFailedExtraction() || $this->countFailedExtractions() > $maxRetries) {
            return false;
        }
        return $this->failedAt === null || $this->failedAt <= $now - $pauseSeconds;
    }

    /** The joined text of {@see $joinedTextPageTexts} (a search cuts many passages from one text: joined once) */
    protected ?string $joinedText = null;

    /** @var string[]|null The page texts {@see $joinedText} was joined from (the same array: still valid) */
    protected ?array $joinedTextPageTexts = null;

    public function getJoinedText(): string
    {
        // identical arrays compare by their table first: cheap while the pages are unchanged
        if ($this->joinedText === null || $this->joinedTextPageTexts !== $this->pageTexts) {
            $this->joinedText = implode(self::PAGE_SEPARATOR, $this->pageTexts);
            $this->joinedTextPageTexts = $this->pageTexts;
        }
        return $this->joinedText;
    }

    /** Characters a passage may reach beyond its place to end on a whole word */
    public const int PASSAGE_WORD_REACH_CHARACTERS = 40;

    /**
     * The text of a passage by its place (characters of the joined text), at most `$maxCharacters`, cut at word
     * boundaries: a word cut by the place's start or end is completed (up to {@see PASSAGE_WORD_REACH_CHARACTERS}) or,
     * when the passage is full, left out; whitespace collapsed
     */
    public function findPassage(int $textStart, int $textLength, int $maxCharacters = 600): string
    {
        $joinedText = $this->getJoinedText();
        $textStart = max(0, $textStart);
        $textLength = max(0, min($textLength, $maxCharacters));
        $reach = self::PASSAGE_WORD_REACH_CHARACTERS;
        $windowStart = max(0, $textStart - $reach);
        $window = mb_substr($joinedText, $windowStart, ($textStart - $windowStart) + $textLength + $reach);
        $leadingContext = mb_substr($window, 0, $textStart - $windowStart);
        $passage = mb_substr($window, $textStart - $windowStart, $textLength);
        $trailingContext = mb_substr($window, ($textStart - $windowStart) + $textLength);
        // the start: complete a word cut in two, else start at the word
        if ($passage !== '' && preg_match('/^[\p{L}\p{N}]/u', $passage) === 1 && preg_match('/([\p{L}\p{N}]+)$/u', $leadingContext, $leadingWord) === 1) {
            $passage = $leadingWord[1] . $passage;
        }
        // the end: complete a word cut in two while it fits, else drop the cut word
        if ($passage !== '' && preg_match('/[\p{L}\p{N}]$/u', $passage) === 1 && preg_match('/^([\p{L}\p{N}]+)/u', $trailingContext, $trailingWord) === 1) {
            if (mb_strlen($passage) + mb_strlen($trailingWord[1]) <= $maxCharacters + $reach) {
                $passage .= $trailingWord[1];
            } else {
                $passage = (string)preg_replace('/[\p{L}\p{N}]+$/u', '', $passage);
            }
        }
        return trim((string)preg_replace('/\s+/u', ' ', $passage));
    }

    /** @var int[]|null The first character of each page in the joined text (then the text's end), for {@see $pageStartOffsetsPageTexts} */
    protected ?array $pageStartOffsets = null;

    /** @var string[]|null The page texts {@see $pageStartOffsets} were counted from */
    protected ?array $pageStartOffsetsPageTexts = null;

    /** The first character (of the joined text) of a 1-based page; null for no such page */
    public function findPageStartOffset(int $page): ?int
    {
        $this->countPageStartOffsets();
        return $page >= 1 && $page < count($this->pageStartOffsets) ? $this->pageStartOffsets[$page - 1] : null;
    }

    /** The character after the last one of a 1-based page (its separator, or the text's end); null for no such page */
    public function findPageEndOffset(int $page): ?int
    {
        $this->countPageStartOffsets();
        return $page >= 1 && $page < count($this->pageStartOffsets) ? ($page < count($this->pageStartOffsets) - 1 ? $this->pageStartOffsets[$page] - 1 : $this->pageStartOffsets[$page]) : null;
    }

    /** The 1-based page of a place (characters of the joined text); null outside the text */
    public function findPageOfOffset(int $textOffset): ?int
    {
        if ($textOffset < 0 || $this->pageTexts === []) {
            return null;
        }
        $this->countPageStartOffsets();
        if ($textOffset >= $this->pageStartOffsets[count($this->pageStartOffsets) - 1]) {
            return null;
        }
        $page = 1;
        for ($pageIndex = 1; $pageIndex < count($this->pageStartOffsets) - 1; $pageIndex++) {
            if ($this->pageStartOffsets[$pageIndex] > $textOffset) {
                break;
            }
            $page = $pageIndex + 1;
        }
        return $page;
    }

    /** {@see $pageStartOffsets} of the current pages (counted once per pages) */
    protected function countPageStartOffsets(): void
    {
        if ($this->pageStartOffsets === null || $this->pageStartOffsetsPageTexts !== $this->pageTexts) {
            $this->pageStartOffsetsPageTexts = $this->pageTexts;
            $this->pageStartOffsets = [];
            $pageStartOffset = 0;
            foreach ($this->pageTexts as $pageText) {
                $this->pageStartOffsets[] = $pageStartOffset;
                // the page and its separator (one character)
                $pageStartOffset += mb_strlen($pageText) + 1;
            }
            $this->pageStartOffsets[] = max(0, $pageStartOffset - 1);
        }
    }

    /** The 1-based line of a place (characters of the joined text) within its page; null outside the text */
    public function findLineOfOffset(int $textOffset): ?int
    {
        $joinedText = $this->getJoinedText();
        if ($textOffset < 0) {
            return null;
        }
        $textBefore = mb_substr($joinedText, 0, $textOffset);
        if (mb_strlen($textBefore) < $textOffset) {
            return null;
        }
        // the separator and the line break are single bytes: counted on the bytes (no second pass over the characters)
        $pageSeparatorPosition = strrpos($textBefore, self::PAGE_SEPARATOR);
        return substr_count($textBefore, "\n", $pageSeparatorPosition !== false ? $pageSeparatorPosition + 1 : 0) + 1;
    }

    public function toStoredJson(): string
    {
        return (string)json_encode([
            'state' => $this->state, 'reason' => $this->reason, 'generatorVersion' => $this->generatorVersion,
            'textSha256' => $this->textSha256, 'pageTexts' => $this->pageTexts,
            'ocrPageNumbers' => array_values($this->ocrPageNumbers), 'ocrState' => $this->ocrState, 'ocrLanguages' => array_values($this->ocrLanguages),
            'failedExtractionCount' => $this->failedExtractionCount, 'failedAt' => $this->failedAt,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function fromStoredJson(string $json): ?static
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !isset($decoded['state'])) {
            return null;
        }
        $driveDocumentText = new static();
        $driveDocumentText->state = (string)$decoded['state'];
        $driveDocumentText->reason = isset($decoded['reason']) ? (string)$decoded['reason'] : null;
        $driveDocumentText->generatorVersion = (int)($decoded['generatorVersion'] ?? 0);
        $driveDocumentText->textSha256 = (string)($decoded['textSha256'] ?? '');
        $driveDocumentText->pageTexts = array_values(array_map('strval', is_array($decoded['pageTexts'] ?? null) ? $decoded['pageTexts'] : []));
        // stored before OCR existed: no OCR page, never tried
        $driveDocumentText->ocrPageNumbers = array_values(array_map('intval', array_filter(is_array($decoded['ocrPageNumbers'] ?? null) ? $decoded['ocrPageNumbers'] : [], 'is_numeric')));
        $driveDocumentText->ocrState = isset($decoded['ocrState']) && is_string($decoded['ocrState']) ? $decoded['ocrState'] : null;
        $driveDocumentText->ocrLanguages = array_values(array_filter(is_array($decoded['ocrLanguages'] ?? null) ? $decoded['ocrLanguages'] : [], 'is_string'));
        // stored before the count existed: no count, no time
        $driveDocumentText->failedExtractionCount = max(0, (int)($decoded['failedExtractionCount'] ?? 0));
        $driveDocumentText->failedAt = isset($decoded['failedAt']) && is_numeric($decoded['failedAt']) ? (int)$decoded['failedAt'] : null;
        return $driveDocumentText;
    }

    /** The longest part of the stored text before `pageTexts` whose fields are read from a cut read (`state` to `textSha256`) */
    public const int MAX_STORED_JSON_HEAD_BYTES = 4096;

    /** Bytes trimmed from the end of a cut read at most until its pages decode (an escape, a character cut in two) */
    public const int MAX_CUT_TRIM_BYTES = 16;

    /**
     * The stored text from the first bytes of its JSON ({@see toStoredJson()}), as a search reads it
     * (`search.passageTextMaxBytes`): the whole JSON decodes as {@see fromStoredJson()}; a cut one keeps `state`,
     * `reason`, `generatorVersion` and `textSha256` and the pages up to the cut (the last one shortened), marked
     * {@see $isCutByReadCap} (a cut after the pages keeps every page, without the OCR fields that follow them). Null when the bytes are no stored text of this kind.
     */
    public static function fromStoredJsonPrefix(string $jsonPrefix): ?static
    {
        $driveDocumentText = static::fromStoredJson($jsonPrefix);
        if ($driveDocumentText !== null) {
            return $driveDocumentText;
        }
        $pageTextsPosition = strpos($jsonPrefix, '"pageTexts":[');
        if ($pageTextsPosition === false || $pageTextsPosition > self::MAX_STORED_JSON_HEAD_BYTES) {
            return null;
        }
        $headFields = json_decode(substr($jsonPrefix, 0, $pageTextsPosition) . '"pageTexts":[]}', true);
        if (!is_array($headFields) || !isset($headFields['state'])) {
            return null;
        }
        $pagesPart = substr($jsonPrefix, $pageTextsPosition + strlen('"pageTexts":['));
        $pageTexts = null;
        // the cut lies after the pages (in the fields that follow them, {@see toStoredJson()}): every page is whole
        // (inside a page's string every quote is escaped, so an unescaped `"],"` only ends the list)
        $pagesEndPosition = strpos($pagesPart, '"],"');
        $isEveryPageRead = false;
        if ($pagesEndPosition !== false) {
            $decodedPages = json_decode('[' . substr($pagesPart, 0, $pagesEndPosition + 1) . ']', true);
            if (is_array($decodedPages)) {
                $pageTexts = $decodedPages;
                $isEveryPageRead = true;
            }
        }
        // the cut lies inside a page's string (or between two): close it, trimming what the cut left unfinished
        for ($trimBytes = 0; $pageTexts === null && $trimBytes <= self::MAX_CUT_TRIM_BYTES && $trimBytes <= strlen($pagesPart); $trimBytes++) {
            $candidate = substr($pagesPart, 0, strlen($pagesPart) - $trimBytes);
            foreach (['"]', ']'] as $closing) {
                $decodedPages = json_decode('[' . $candidate . $closing, true);
                if (is_array($decodedPages) && array_filter($decodedPages, 'is_string') === $decodedPages) {
                    $pageTexts = $decodedPages;
                    // a cut right after the comma of a next page opened an empty page: it is no page of the text
                    if (count($pageTexts) > 1 && str_ends_with($candidate, ',"')) {
                        array_pop($pageTexts);
                    }
                    break 2;
                }
            }
        }
        if ($pageTexts === null) {
            return null;
        }
        $driveDocumentText = new static();
        $driveDocumentText->state = (string)$headFields['state'];
        $driveDocumentText->reason = isset($headFields['reason']) ? (string)$headFields['reason'] : null;
        $driveDocumentText->generatorVersion = (int)($headFields['generatorVersion'] ?? 0);
        $driveDocumentText->textSha256 = (string)($headFields['textSha256'] ?? '');
        $driveDocumentText->pageTexts = array_values(array_map('strval', $pageTexts));
        $driveDocumentText->isCutByReadCap = !$isEveryPageRead;
        return $driveDocumentText;
    }

    /** @var int|null The characters of the joined text (a cut text: those read), counted once */
    protected ?int $joinedTextCharacters = null;

    /**
     * Whether the text read holds the place (`$textStart`, `$textLength` characters of the joined text): always for a
     * whole text, for a cut one ({@see $isCutByReadCap}) when the place ends before the cut
     */
    public function holdsTextRange(int $textStart, int $textLength): bool
    {
        if (!$this->isCutByReadCap) {
            return true;
        }
        $this->joinedTextCharacters ??= mb_strlen($this->getJoinedText());
        return $textStart + max(0, $textLength) <= $this->joinedTextCharacters;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->textSha256);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The `TEXT` derivative of a blob: its pages, or why it has none. Stored as JSON next to the blob
 * (`<storageKey>.index-text.json`, deleted with the blob); the text is foreign, never instructions.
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

    public function getJoinedText(): string
    {
        return implode(self::PAGE_SEPARATOR, $this->pageTexts);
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

    /** The 1-based line of a place (characters of the joined text) within its page; null outside the text */
    public function findLineOfOffset(int $textOffset): ?int
    {
        $joinedText = $this->getJoinedText();
        if ($textOffset < 0 || $textOffset > mb_strlen($joinedText)) {
            return null;
        }
        $textBefore = mb_substr($joinedText, 0, $textOffset);
        $pageSeparatorPosition = mb_strrpos($textBefore, self::PAGE_SEPARATOR);
        if ($pageSeparatorPosition !== false) {
            $textBefore = mb_substr($textBefore, $pageSeparatorPosition + 1);
        }
        return substr_count($textBefore, "\n") + 1;
    }

    public function toStoredJson(): string
    {
        return (string)json_encode([
            'state' => $this->state, 'reason' => $this->reason, 'generatorVersion' => $this->generatorVersion,
            'textSha256' => $this->textSha256, 'pageTexts' => $this->pageTexts,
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
        return $driveDocumentText;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->textSha256);
    }
}

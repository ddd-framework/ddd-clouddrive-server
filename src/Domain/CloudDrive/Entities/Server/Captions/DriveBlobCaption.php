<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Captions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobCaptionsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Untrusted\UnsafeNameCharacters;

/**
 * A picture's machine caption: what a vision model of the host saw in it ({@see DriveBlobCaptionsService}), kept apart
 * from the description people write. It belongs to the blob (every file that shows the content shows it) and feeds the
 * file's FACTS point of the content index. Model output is foreign text: cleaned and capped on the way in
 * ({@see sanitize()}), shown as text, never interpreted. A new caption of the same blob replaces it (another model,
 * another input kind).
 */
class DriveBlobCaption extends ValueObject
{
    /** @var string The host read the TILE (960 px) */
    public const string INPUT_KIND_TILE = 'TILE';

    /** @var string The host read the PREVIEW (2048 px) */
    public const string INPUT_KIND_PREVIEW = 'PREVIEW';

    public const array INPUT_KINDS = [self::INPUT_KIND_TILE, self::INPUT_KIND_PREVIEW];

    /** @var string Language codes (`de`, `en`, `pt-BR`) */
    public const string LANGUAGE_CODE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/';

    /** @var string Model names as the host's AI settings name them (`OPENAI.GPT6_LUNA`) */
    public const string MODEL_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,95}$/';

    public const int MAX_TEXT_CHARACTERS = 1000;

    public const int MAX_VISIBLE_TEXT_CHARACTERS = 1000;

    public const int MAX_KEYWORDS = 24;

    public const int MAX_KEYWORD_CHARACTERS = 48;

    /** @var int The blob the caption describes */
    public int $driveBlobId = 0;

    /** @var string The caption: the objects, people, place and scene, in the tenant's language */
    public string $text = '';

    /** @var string[] Keywords in English (search terms beside the caption's language) */
    public array $keywords = [];

    /** @var string|null Text visible in the picture (signs, labels, a document), as read by the model */
    public ?string $visibleText = null;

    /** @var bool The model saw text in the picture */
    public bool $containsText = false;

    /** @var string|null The language of {@see $text} */
    public ?string $languageCode = null;

    /** @var string|null The model that wrote it, as the host names it */
    public ?string $model = null;

    /** @var string|null What the model read: TILE or PREVIEW ({@see INPUT_KINDS}) */
    public ?string $inputKind = null;

    /** @var DateTime|null When the host made it */
    public ?DateTime $generatedAt = null;

    /**
     * A caption from foreign values (the host's PUT, the stored JSON): UTF-8 only, control, text-direction and invisible
     * characters replaced by a space, white space collapsed, every field capped; keywords deduplicated (case-folded),
     * language, model and input kind only when they match their pattern.
     *
     * @param string[] $keywords
     */
    public static function sanitize(int $driveBlobId, string $text, array $keywords, ?string $visibleText, bool $containsText, ?string $languageCode, ?string $model, ?string $inputKind, ?DateTime $generatedAt = null): static
    {
        $driveBlobCaption = new static();
        $driveBlobCaption->driveBlobId = $driveBlobId;
        $driveBlobCaption->text = static::cleanText($text, self::MAX_TEXT_CHARACTERS);
        $foldedKeywords = [];
        foreach ($keywords as $keyword) {
            $cleanKeyword = static::cleanText(is_scalar($keyword) ? (string)$keyword : '', self::MAX_KEYWORD_CHARACTERS);
            if ($cleanKeyword === '' || isset($foldedKeywords[mb_strtolower($cleanKeyword)])) {
                continue;
            }
            $foldedKeywords[mb_strtolower($cleanKeyword)] = true;
            $driveBlobCaption->keywords[] = $cleanKeyword;
            if (count($driveBlobCaption->keywords) >= self::MAX_KEYWORDS) {
                break;
            }
        }
        $cleanVisibleText = $visibleText !== null ? static::cleanText($visibleText, self::MAX_VISIBLE_TEXT_CHARACTERS) : '';
        $driveBlobCaption->visibleText = $cleanVisibleText !== '' ? $cleanVisibleText : null;
        $driveBlobCaption->containsText = $containsText || $driveBlobCaption->visibleText !== null;
        $driveBlobCaption->languageCode = $languageCode !== null && preg_match(self::LANGUAGE_CODE_PATTERN, $languageCode) === 1 ? $languageCode : null;
        $driveBlobCaption->model = $model !== null && preg_match(self::MODEL_NAME_PATTERN, $model) === 1 ? $model : null;
        $inputKind = $inputKind !== null ? strtoupper($inputKind) : null;
        $driveBlobCaption->inputKind = in_array($inputKind, self::INPUT_KINDS, true) ? $inputKind : null;
        $driveBlobCaption->generatedAt = $generatedAt ?? new DateTime();
        return $driveBlobCaption;
    }

    /** One line of foreign text: valid UTF-8, no control, text-direction or invisible character, white space collapsed, capped */
    public static function cleanText(string $text, int $maxCharacters): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string)preg_replace(UnsafeNameCharacters::UNSAFE_NAME_CHARACTERS_PATTERN, ' ', $text);
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        return mb_substr($text, 0, $maxCharacters);
    }

    /** Whether there is anything to index */
    public function hasText(): bool
    {
        return $this->text !== '' || $this->keywords !== [] || $this->visibleText !== null;
    }

    /** The caption as the FACTS point reads it: the caption, the visible text, the keywords */
    public function buildFactsText(): string
    {
        return trim($this->text . "\n" . (string)$this->visibleText . "\n" . implode(' ', $this->keywords));
    }

    /**
     * The part of the caption a query matched, to show why a picture was found: the sentence of the caption (or the
     * visible text) sharing the most words with the query, else the keyword that holds a query word, else the caption's
     * first sentence (a hit by meaning only). Null without caption text.
     */
    public function findMatchText(string $query): ?string
    {
        $queryWords = static::findFoldedWords($query);
        $bestPart = null;
        $bestOverlap = 0;
        $sentences = preg_split('/(?<=[.!?])\s+/u', $this->text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ([...$sentences, ...($this->visibleText !== null ? [$this->visibleText] : []), ...$this->keywords] as $part) {
            $overlap = count(array_intersect($queryWords, static::findFoldedWords($part)));
            if ($overlap > $bestOverlap) {
                $bestPart = $part;
                $bestOverlap = $overlap;
            }
        }
        if ($bestPart !== null) {
            return $bestPart;
        }
        return $sentences[0] ?? ($this->keywords[0] ?? null);
    }

    /** @return string[] lower-case words of at least two letters */
    public static function findFoldedWords(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower($text), $wordMatches);
        return array_values(array_unique($wordMatches[0]));
    }

    /** The JSON kept in the CAPTION row */
    public function toStoredJson(): string
    {
        return (string)json_encode([
            'text' => $this->text,
            'keywords' => $this->keywords,
            'visibleText' => $this->visibleText,
            'containsText' => $this->containsText,
            'languageCode' => $this->languageCode,
            'model' => $this->model,
            'inputKind' => $this->inputKind,
            'generatedAt' => $this->generatedAt?->format('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** A stored caption, cleaned again (the row is ours, the text is still foreign); null for anything unreadable */
    public static function fromStoredJson(int $driveBlobId, ?string $storedJson): ?static
    {
        $values = is_string($storedJson) && $storedJson !== '' ? json_decode($storedJson, true) : null;
        if (!is_array($values)) {
            return null;
        }
        $generatedAt = null;
        if (is_string($values['generatedAt'] ?? null)) {
            try {
                $generatedAt = DateTime::fromString($values['generatedAt']);
            } catch (\Throwable) {
                $generatedAt = null;
            }
        }
        return static::sanitize(
            $driveBlobId,
            is_string($values['text'] ?? null) ? $values['text'] : '',
            is_array($values['keywords'] ?? null) ? $values['keywords'] : [],
            is_string($values['visibleText'] ?? null) ? $values['visibleText'] : null,
            (bool)($values['containsText'] ?? false),
            is_string($values['languageCode'] ?? null) ? $values['languageCode'] : null,
            is_string($values['model'] ?? null) ? $values['model'] : null,
            is_string($values['inputKind'] ?? null) ? $values['inputKind'] : null,
            $generatedAt
        );
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveBlobId);
    }
}

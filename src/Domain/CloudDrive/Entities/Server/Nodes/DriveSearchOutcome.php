<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchPage;

/**
 * One run of a search over spaces: the answer, and the content search's page behind it (null when the words were
 * searched by name); the page's run feeds the spelling check, the place counts and the facets of the same request
 */
class DriveSearchOutcome extends ValueObject
{
    public DriveSearchResult $driveSearchResult;

    public ?DriveContentSearchPage $contentSearchPage = null;

    /**
     * A query found only by its translations or by meaning is corrected when each of its words has at least this many
     * letters ({@see isCorrectionAllowed()}); a shorter one is more often a real word of its own (offered only)
     */
    public const int MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS = 7;

    public static function create(DriveSearchResult $driveSearchResult, ?DriveContentSearchPage $contentSearchPage = null): static
    {
        $driveSearchOutcome = new static();
        $driveSearchOutcome->driveSearchResult = $driveSearchResult;
        $driveSearchOutcome->contentSearchPage = $contentSearchPage;
        return $driveSearchOutcome;
    }

    /**
     * Whether a spelling correction may REPLACE the query: the query and its translations found no file by a word (a
     * name search: no file at all). A real word without a hit of its own whose translations hit ("zahn" by "tooth")
     * keeps its hits; the correction is offered as `didYouMean` only.
     */
    public function isCorrectionAllowed(?string $query = null): bool
    {
        if ($this->contentSearchPage?->run === null) {
            return $this->driveSearchResult->items->count() === 0;
        }
        if (!$this->contentSearchPage->run->hasWordHits()) {
            return true;
        }
        // only translations or meaning found it, and the typed words are long: a typo the model translated
        // ("lernkatren" -> "flashcards") far more often than a word of its own (a short one: "zahn" -> "tooth")
        return $query !== null && !$this->contentSearchPage->run->hasOwnWordHits() && static::isLongEnoughToCorrectOverTranslations($query);
    }

    /** A query of {@see MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS} letters or more in every word */
    public static function isLongEnoughToCorrectOverTranslations(string $query): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $word) {
            if (mb_strlen($word) < static::MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS) {
                return false;
            }
        }
        return $words !== [];
    }

    /** Whether a hit above the cut matched the query as typed (by name or words, not by a translation); a name search: any hit */
    public function hasLiteralHits(): bool
    {
        return $this->contentSearchPage?->run !== null
            ? $this->contentSearchPage->run->hasLiteralHitsAboveCut()
            : $this->driveSearchResult->items->count() > 0;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

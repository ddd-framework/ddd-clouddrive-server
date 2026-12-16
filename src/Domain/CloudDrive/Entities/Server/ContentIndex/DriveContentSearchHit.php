<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPassages;

/**
 * One file or folder a content search found, accepted by PostgreSQL: its node, how it matched and, for a passage of its
 * text, the passage (foreign text: shown as text, never interpreted) and its page.
 */
class DriveContentSearchHit extends ValueObject
{
    public const string MATCHED_BY_MEANING = 'MEANING';

    public const string MATCHED_BY_WORDS = 'WORDS';

    public const string MATCHED_BY_NAME = 'NAME';

    /** Found by a translation of the query (the host's `translatedTerms`): {@see $translatedTerm} names it */
    public const string MATCHED_BY_TRANSLATION = 'TRANSLATION';

    /** Found in a passage of the file's text */
    public const string MATCHED_PART_PASSAGE = 'PASSAGE';

    /** Found by the file's facts: its name, path, description or tags ("matched by its description") */
    public const string MATCHED_PART_DESCRIPTION = 'DESCRIPTION';

    /** Rank classes, best first (the client's `DriveNodeListItem::RANK_CLASSES` name the same values) */
    public const string RANK_CLASS_EXACT_NAME = 'EXACT_NAME';

    public const string RANK_CLASS_NAME_PREFIX = 'NAME_PREFIX';

    public const string RANK_CLASS_PHRASE = 'PHRASE';

    public const string RANK_CLASS_ALL_WORDS = 'ALL_WORDS';

    /** Holds a translation of the query (the host's `translatedTerms`) in its name or words; below the literal classes */
    public const string RANK_CLASS_TRANSLATED_WORDS = 'TRANSLATED_WORDS';

    /**
     * Holds the query's words only in its facts beside the name (description, tags, path), not in its name or text:
     * below the name and content classes, under the cut when the search has name or content hits
     */
    public const string RANK_CLASS_DESCRIPTION_WORDS = 'DESCRIPTION_WORDS';

    public const string RANK_CLASS_MEANING = 'MEANING';

    public const string RANK_CLASS_SOME_WORDS = 'SOME_WORDS';

    /** @var string[] */
    public const array RANK_CLASSES = [
        self::RANK_CLASS_EXACT_NAME, self::RANK_CLASS_NAME_PREFIX, self::RANK_CLASS_PHRASE, self::RANK_CLASS_ALL_WORDS,
        self::RANK_CLASS_TRANSLATED_WORDS, self::RANK_CLASS_DESCRIPTION_WORDS, self::RANK_CLASS_MEANING, self::RANK_CLASS_SOME_WORDS,
    ];

    /** @var string[] The classes of a match in the name or the text (a description-only hit is under the cut beside them) */
    public const array LITERAL_RANK_CLASSES = [
        self::RANK_CLASS_EXACT_NAME, self::RANK_CLASS_NAME_PREFIX, self::RANK_CLASS_PHRASE, self::RANK_CLASS_ALL_WORDS,
        self::RANK_CLASS_TRANSLATED_WORDS,
    ];

    /** The passage was left out: the page's time for passages (`search.passagesBudgetMilliseconds`, the request's `deadlineMilliseconds`) was spent before its text was read */
    public const string PASSAGE_OMITTED_REASON_BUDGET = 'BUDGET';

    /**
     * The passage was left out: it lies past the part of a long text a search reads (`search.passageTextMaxBytes`); only
     * for an index point without a passage window (written before 3.20.0)
     */
    public const string PASSAGE_OMITTED_REASON_READ_CAP = 'READ_CAP';

    /** The passage was left out: the hit is past the hits of a page that get one (`search.passageHitsPerPage`) */
    public const string PASSAGE_OMITTED_REASON_PAGE_LIMIT = 'PAGE_LIMIT';

    public const array PASSAGE_OMITTED_REASONS = [self::PASSAGE_OMITTED_REASON_BUDGET, self::PASSAGE_OMITTED_REASON_READ_CAP, self::PASSAGE_OMITTED_REASON_PAGE_LIMIT];

    public const string PAGE_KIND_PAGE = 'PAGE';

    public const string PAGE_KIND_SLIDE = 'SLIDE';

    public const string PAGE_KIND_SHEET = 'SHEET';

    public int $driveNodeId = 0;

    public float $score = 0.0;

    public string $matchedBy = self::MATCHED_BY_NAME;

    public ?string $passage = null;

    /**
     * @var string|null Why a hit found in a passage of its text comes without that passage ({@see PASSAGE_OMITTED_REASONS});
     *     null when it has its passage or was not found in a passage. The hit itself is never dropped for it.
     */
    public ?string $passageOmittedReason = null;

    public ?int $page = null;

    /** @var string|null Which part of the file the index found (`PASSAGE`, `DESCRIPTION`); null for a name hit */
    public ?string $matchedPart = null;

    /** @var string|null The rank class ({@see RANK_CLASSES}) */
    public ?string $rankClass = null;

    /** @var bool Below the search's quality cut (answered only when asked for, after the others) */
    public bool $isBelowCut = false;

    /** @var string|null What {@see $page} counts: PAGE, SLIDE or SHEET */
    public ?string $pageKind = null;

    /** @var int|null The 1-based line of the passage's start in its page (text files); null when unknown */
    public ?int $line = null;

    /**
     * The passage's page was read by OCR; false when the stored text was read and the page was no OCR; null when its
     * text was not read (past `search.passageHitsPerPage`, a name hit): not known
     */
    public ?bool $isReadByOcr = null;

    /** Some passages of the file still wait for their meaning vectors (a backlog); null when not known */
    public ?bool $isMeaningPending = null;

    /**
     * @var string|null The part of a picture's machine caption the query matched (a sentence of the caption, its visible
     *     text or a keyword); null for any other hit
     */
    public ?string $meaningMatchText = null;

    /** @var string|null The machine caption of a picture found by its facts (the match line when it has no description) */
    public ?string $captionText = null;

    /** Start of {@see $meaningMatchText} in {@see $passage} in UTF-16 code units; null when it is not in the passage */
    public ?int $meaningMatchStart = null;

    /** Length of {@see $meaningMatchText} in UTF-16 code units */
    public ?int $meaningMatchLength = null;

    /** @var DriveSearchPassages|null Further passages of the same file (best first), the shown one left out */
    public ?DriveSearchPassages $furtherMatches = null;

    /** A DESCRIPTION_WORDS hit whose words stand only inside compounds there ("hand" in "hand-drawn"): under the cut */
    public bool $isPartialWordMatch = false;

    /** The translated term that found it (`matchedBy` TRANSLATION), e.g. "eye" for the query "auge" */
    public ?string $translatedTerm = null;

    /** The index point of the shown passage (left out of the further passages) */
    public ?string $passagePointId = null;

    /** The cosine similarity of the query's meaning to the hit (its best point), when the meaning search found it */
    public ?float $meaningSimilarity = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}

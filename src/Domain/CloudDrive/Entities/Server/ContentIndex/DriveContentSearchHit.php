<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One file or folder a content search found, accepted by PostgreSQL: its node, how it matched and, for a passage of its
 * text, the passage (foreign text: shown as text, never interpreted) and its page.
 */
class DriveContentSearchHit extends ValueObject
{
    public const string MATCHED_BY_MEANING = 'MEANING';

    public const string MATCHED_BY_WORDS = 'WORDS';

    public const string MATCHED_BY_NAME = 'NAME';

    /** Found in a passage of the file's text */
    public const string MATCHED_PART_PASSAGE = 'PASSAGE';

    /** Found by the file's facts: its name, path, description or tags ("matched by its description") */
    public const string MATCHED_PART_DESCRIPTION = 'DESCRIPTION';

    /** Rank classes, best first (the client's `DriveNodeListItem::RANK_CLASSES` name the same values) */
    public const string RANK_CLASS_EXACT_NAME = 'EXACT_NAME';

    public const string RANK_CLASS_NAME_PREFIX = 'NAME_PREFIX';

    public const string RANK_CLASS_PHRASE = 'PHRASE';

    public const string RANK_CLASS_ALL_WORDS = 'ALL_WORDS';

    public const string RANK_CLASS_MEANING = 'MEANING';

    public const string RANK_CLASS_SOME_WORDS = 'SOME_WORDS';

    /** @var string[] */
    public const array RANK_CLASSES = [
        self::RANK_CLASS_EXACT_NAME, self::RANK_CLASS_NAME_PREFIX, self::RANK_CLASS_PHRASE, self::RANK_CLASS_ALL_WORDS,
        self::RANK_CLASS_MEANING, self::RANK_CLASS_SOME_WORDS,
    ];

    public const string PAGE_KIND_PAGE = 'PAGE';

    public const string PAGE_KIND_SLIDE = 'SLIDE';

    public const string PAGE_KIND_SHEET = 'SHEET';

    public int $driveNodeId = 0;

    public float $score = 0.0;

    public string $matchedBy = self::MATCHED_BY_NAME;

    public ?string $passage = null;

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

    /** @var bool The passage's page was read by OCR (a scanned page without text layer): its words may hold reading errors */
    public bool $isReadByOcr = false;

    /**
     * @var string|null The part of a picture's machine caption the query matched (a sentence of the caption, its visible
     *     text or a keyword); null for any other hit
     */
    public ?string $meaningMatchText = null;

    /** @var string|null The machine caption of a picture found by its facts (the match line when it has no description) */
    public ?string $captionText = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}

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
    public function isCorrectionAllowed(): bool
    {
        return $this->contentSearchPage?->run !== null
            ? !$this->contentSearchPage->run->hasWordHits()
            : $this->driveSearchResult->items->count() === 0;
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

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One page of a content search: the accepted hits of the page in order, whether more follow, and whether the meaning
 * (dense) part answered or was skipped (and why).
 */
class DriveContentSearchPage extends ValueObject
{
    public DriveContentSearchHits $hits;

    public bool $hasMore = false;

    public bool $isMeaningSearchAvailable = false;

    /** @var bool The meaning part was skipped (the query vector did not come within the meaning deadline): words and name only */
    public bool $meaningSkipped = false;

    /** @var string|null Why ({@see DriveQueryEmbedding::SKIPPED_REASON_DEADLINE}, `EMBEDDER_UNAVAILABLE`) */
    public ?string $meaningSkippedReason = null;

    /** @var bool The quality cut ran for this search */
    public bool $isQualityCutApplied = false;

    /** Only meaning hits, too close together or too weak: none above the cut (`isMeaningUncertain` of the answer) */
    public bool $isMeaningUncertain = false;

    /** The best cosine similarity of the meaning search among the run's candidates (null: no meaning hit) */
    public ?float $bestMeaningSimilarity = null;

    /** @var int|null Hits of the page whose meaning vectors are partly owed ({@see DriveContentSearchHit::$isMeaningPending}); null when not known */
    public ?int $meaningPendingFileCount = null;

    /** The fifth best such similarity (the last one when fewer) */
    public ?float $meaningSimilarityAtRank5 = null;

    /** @var int Hits below the quality cut (left out unless asked for) */
    public int $belowCutCount = 0;

    /** @var string[] What the page left out past the enrichment budget (`DriveSearchService::SKIPPED_STAGE_*`) */
    public array $skippedStages = [];

    /** @var string[] The query's content words (folded): the words a hit's name and passage are highlighted by */
    public array $queryTokens = [];

    /** @var int The milliseconds the page spent on its passages, further matches and matched sentences (not its ranking) */
    public int $enrichmentMilliseconds = 0;

    /** @var string The milliseconds of the search's phases, for the log (`embed=… index=… names=… …`) */
    public string $phaseTimings = '';

    /** The run the page was cut from (its candidates count the search's hits and facets); never serialised */
    public ?DriveContentSearchRun $run = null;

    public function __construct()
    {
        $this->hits = new DriveContentSearchHits();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

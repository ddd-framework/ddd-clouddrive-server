<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;

/**
 * One pass of a content search over its candidates, before a page is cut: every candidate in its final order (above
 * the cut first, then rank class, then fused score) with the cut marked, and what the page and the counts need of it.
 * Built and read inside {@see \DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService} only; never serialised.
 */
class DriveContentSearchRun extends ValueObject
{
    public DriveContentSearchCandidates $candidates;

    /** @var DriveNodes The accepted nodes of the candidates (any order) */
    public DriveNodes $acceptedNodes;

    /** The query of the index (vectors and filters), for further passages of the page */
    public ?DriveIndexQuery $indexQuery = null;

    /** @var string[] The query's folded content words */
    public array $queryTokens = [];

    public bool $isMeaningSearchAvailable = false;

    public bool $meaningSkipped = false;

    public ?string $meaningSkippedReason = null;

    public bool $isQualityCutApplied = false;

    /**
     * Whether the search found only meaning hits whose similarities lie too close together (or too low) to tell a
     * match from noise: none of them is above the cut ({@see \DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService::isMeaningSeparationWeak()})
     */
    public bool $isMeaningUncertain = false;

    /** @var bool The query is a question, not keywords (`DriveContentSearchService::isQuestionQuery()`): its cut reads meaning so */
    public bool $isQuestion = false;

    /** @var string[] The folded words of the host's translations of the query (highlighted beside the query's own) */
    public array $translatedTokens = [];

    /** Whether a ranking stopped at its candidate limit: more hits may exist than the run holds (a count is "at least") */
    public bool $isCandidateLimitReached = false;

    /** The candidate limit the run ranked with: a run at {@see \DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService::MAX_CANDIDATES} serves the counts and facets too */
    public int $candidateLimit = 0;

    /** The query's embedding the run used (a vector or the reason it was skipped): a further run of the same request reuses it */
    public ?DriveQueryEmbedding $queryEmbedding = null;

    /**
     * The same candidates ranked without the list's type and time filters (asked with the facets of a filtered search):
     * the facets count from it instead of a second run; null otherwise
     */
    public ?DriveContentSearchRun $unfilteredRun = null;

    /**
     * @var bool A text the page's further matches needed was not read within `search.furtherMatchesBudgetMilliseconds`
     *     (its hit came without further matches; `skippedStages` FURTHER_MATCHES)
     */
    public bool $isFurtherMatchTextNotReadInTime = false;

    /** @var string `phase=milliseconds` pairs of the run */
    public string $phaseTimings = '';

    /**
     * @var array<int, \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob> The released blob of each index hit's node by node
     *     id (an implementation-detail cache of the run, never serialised)
     */
    public array $currentBlobsByNodeId = [];

    public function __construct()
    {
        $this->candidates = new DriveContentSearchCandidates();
        $this->acceptedNodes = new DriveNodes();
        parent::__construct();
    }

    /**
     * Whether a hit above the cut matched the query as typed: by name, by all words or the phrase (not by a
     * translation, meaning, some words or the description only). A search without one gets a spelling suggestion:
     * translations of a misspelt word ("lernkraten") do not hide its correction.
     */
    public function hasLiteralHitsAboveCut(): bool
    {
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if (!$driveContentSearchHit->isBelowCut && in_array($driveContentSearchHit->rankClass, DriveContentSearchHit::LITERAL_RANK_CLASSES, true)
                && $driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any candidate (above or below the cut) was found by a word: of the query (some, all, in the description)
     * or of a translation; only meaning hits or none: false. A spelling correction replaces the query only without one.
     */
    public function hasWordHits(): bool
    {
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a translation hit above the cut makes the query a word the translations understood, not a typo to offer
     * a correction for: a translation hit holds the translated term as whole words (its passage or its name), so with
     * `$minMeaningSimilarity` 0 (the default from 3.15.3) any one above the cut counts ("zahn": 13 tooth pictures, the
     * best at 0.49); above 0 it must also be at least that close by meaning (`meaningSimilarity`)
     */
    public function hasStrongTranslationHitsAboveCut(float $minMeaningSimilarity): bool
    {
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if (!$driveContentSearchHit->isBelowCut && $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS
                && ($minMeaningSimilarity <= 0.0 || ($driveContentSearchHit->meaningSimilarity !== null && $driveContentSearchHit->meaningSimilarity >= $minMeaningSimilarity))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any candidate (above or below the cut) was found by a word typed (some, all, the phrase, the name, the
     * description), not only by a translation or by meaning. A typo has none: "lernkatren" is found only by its
     * translation "flashcards".
     */
    public function hasOwnWordHits(): bool
    {
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            if (!in_array($driveContentSearchCandidate->hit->rankClass, [DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The cosine similarities of the meaning search among the candidates (above and below the cut), best first, at most
     * `$count`
     *
     * @return float[]
     */
    public function findTopMeaningSimilarities(int $count = 5): array
    {
        $meaningSimilarities = [];
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->meaningSimilarity !== null) {
                $meaningSimilarities[] = $driveContentSearchCandidate->hit->meaningSimilarity;
            }
        }
        rsort($meaningSimilarities);
        return array_slice($meaningSimilarities, 0, max(0, $count));
    }

    /** The candidates above the quality cut */
    public function countHitsAboveCut(): int
    {
        $count = 0;
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            if (!$driveContentSearchCandidate->hit->isBelowCut) {
                $count++;
            }
        }
        return $count;
    }

    /** The accepted nodes of the candidates above the quality cut (the hits a facet counts) */
    public function findNodesAboveCut(): DriveNodes
    {
        $nodesById = [];
        foreach ($this->acceptedNodes->getElements() as $driveNode) {
            $nodesById[(int)$driveNode->id] = $driveNode;
        }
        $nodesAboveCut = new DriveNodes();
        foreach ($this->candidates->getElements() as $driveContentSearchCandidate) {
            $driveNode = $nodesById[$driveContentSearchCandidate->hit->driveNodeId] ?? null;
            if ($driveNode !== null && !$driveContentSearchCandidate->hit->isBelowCut) {
                $nodesAboveCut->add($driveNode);
            }
        }
        return $nodesAboveCut;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

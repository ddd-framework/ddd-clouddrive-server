<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaptions;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchPage;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentTexts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPassage;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowRead;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowReads;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPassages;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRange;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveUnreadableFileCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveMeaningBacklogReader;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The content part of a search (`inContent=true`; plan 14 › Search): the names (PostgreSQL's trigram index) and the
 * content index (words and, with an embedder, meaning) fused by reciprocal rank, every candidate accepted by
 * PostgreSQL before it is shown — the searched spaces (the caller's rights), trash, system folders, the request's
 * filters, and for a passage the file's current version and text. The index holds no rights: a hit PostgreSQL does not
 * accept is dropped. Null when the tenant has no content index or it does not answer (the search then answers by name
 * and names `inContent` unsupported); never throws for the index.
 */
class DriveContentSearchService extends Service
{
    /** Reciprocal rank fusion constant */
    public const int FUSION_RANK_CONSTANT = 60;

    /** Candidates of each ranking beyond the page asked for (more = deeper pages, a slower first page) */
    public const int MIN_CANDIDATES = 100;

    public const int MAX_CANDIDATES = 400;

    /** Characters of a passage shown with a hit */
    public const int PASSAGE_CHARACTERS = 600;

    /** The description length (characters) at which a DESCRIPTION_WORDS hit's score is divided by 1 + ln 2 */
    public const int DESCRIPTION_LENGTH_NORM_CHARACTERS = 200;

    /** Translations of a query searched at most */
    public const int MAX_TRANSLATED_TERMS = 6;

    public const int MAX_TRANSLATED_TERM_CHARACTERS = 60;

    /** Name candidates per translated term */
    public const int TRANSLATED_NAME_CANDIDATES = 50;

    /** The weak-separation guard compares the best meaning score with this rank's */
    public const int MEANING_SPREAD_RANK = 5;

    /**
     * A query of at least this many words, more of them function words than content words, is a question, not keywords
     * ("Was gibt es bei der Aktion im Frühling zu gewinnen?"): its meaning hits are ordered by their similarity, not
     * lifted by one of its words ({@see isQuestionQuery()})
     */
    public const int QUESTION_MIN_WORDS = 5;

    /** Sentences of a page's meaning passages embedded at most (one embedder call) */
    public const int MAX_MEANING_SENTENCES = 32;

    /**
     * Seconds the matched sentence is not looked for after its embedder call ran past
     * `search.meaningMatchDeadlineMilliseconds` or failed: an aborted call still occupies a CPU embedder (Ollama logs
     * it as 400 and may finish it), so the next searches' query vectors would queue behind it. Logged once per pause.
     */
    public const int MEANING_SENTENCES_PAUSE_SECONDS = 300;

    public const string MEANING_SENTENCES_PAUSE_KEY_PREFIX = 'clouddrive.meaningSentencesPaused.';

    /** Shorter sentences are joined to the next */
    public const int MIN_MEANING_SENTENCE_CHARACTERS = 20;

    /** A search slower than this many milliseconds logs its phases (warning) */
    public const int SLOW_SEARCH_MILLISECONDS = 1000;

    /**
     * One page of content search hits in the given spaces, or null when the content search is not available here.
     * The page's hits carry their passage, further passages of the same file (`search.furtherMatchesPerHit`) and, for
     * a hit found by meaning, the passage sentence closest to the query (`search.meaningMatchDeadlineMilliseconds`).
     *
     * @param int[] $driveSpaceIds the searched spaces (the caller reads every one)
     * @param int[] $includeSystemOfSpaceIds the spaces whose system nodes are shown
     * @param bool $includeBelowCut answer the hits below the quality cut too (after the others, `isBelowCut`)
     * @param string[] $translatedTerms the host's translations of the query ({@see runCandidateSearch()})
     * @param DriveQueryEmbedding|null $sharedQueryEmbedding an embedding of this request to reuse (no embedder call)
     * @param DriveNodeListQuery|null $unfilteredListQuery the list query without its type and time filters: the run
     *     ranks the same candidates without them too ({@see DriveContentSearchRun::$unfilteredRun}, the facets)
     */
    public function searchContentPage(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, int $offset, int $limit, bool $includeBelowCut = false, array $translatedTerms = [], ?int $minCandidateLimit = null, ?DriveQueryEmbedding $sharedQueryEmbedding = null, ?DriveNodeListQuery $unfilteredListQuery = null): ?DriveContentSearchPage
    {
        $startedAt = hrtime(true);
        $candidateLimit = max(self::MIN_CANDIDATES, $minCandidateLimit ?? 0, min(self::MAX_CANDIDATES, ($offset + $limit) * 2));
        $candidateLimit = min(self::MAX_CANDIDATES, $candidateLimit);
        $driveContentSearchRun = $this->runCandidateSearch($query, $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, $candidateLimit, $translatedTerms, $sharedQueryEmbedding, $unfilteredListQuery);
        if ($driveContentSearchRun === null) {
            return null;
        }
        $driveContentSearchPage = new DriveContentSearchPage();
        $driveContentSearchPage->isMeaningSearchAvailable = $driveContentSearchRun->isMeaningSearchAvailable;
        $driveContentSearchPage->meaningSkipped = $driveContentSearchRun->meaningSkipped;
        $driveContentSearchPage->meaningSkippedReason = $driveContentSearchRun->meaningSkippedReason;
        $driveContentSearchPage->isQualityCutApplied = $driveContentSearchRun->isQualityCutApplied;
        $driveContentSearchPage->queryTokens = array_values(array_unique([...$driveContentSearchRun->queryTokens, ...$driveContentSearchRun->translatedTokens]));
        $driveContentSearchPage->isMeaningUncertain = $driveContentSearchRun->isMeaningUncertain;
        $topMeaningSimilarities = $driveContentSearchRun->findTopMeaningSimilarities(self::MEANING_SPREAD_RANK);
        $driveContentSearchPage->bestMeaningSimilarity = $topMeaningSimilarities[0] ?? null;
        $driveContentSearchPage->meaningSimilarityAtRank5 = $topMeaningSimilarities !== [] ? $topMeaningSimilarities[count($topMeaningSimilarities) - 1] : null;
        $driveContentSearchPage->run = $driveContentSearchRun;
        $shownCandidates = [];
        foreach ($driveContentSearchRun->candidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->isBelowCut) {
                $driveContentSearchPage->belowCutCount++;
                if (!$includeBelowCut) {
                    continue;
                }
            }
            $shownCandidates[] = $driveContentSearchCandidate;
        }
        $driveContentSearchPage->hasMore = count($shownCandidates) > $offset + $limit;
        $pageCandidates = DriveContentSearchCandidates::fromCandidates(array_slice($shownCandidates, $offset, $limit));
        $phaseStartedAt = hrtime(true);
        // the stored texts of the first hits only, read within the passages' time (`search.passagesBudgetMilliseconds`,
        // the request's deadline): a hit whose text did not come in time goes out without its passage, never dropped
        $passageHitsPerPage = static::findPassageHitsPerPage();
        $passageCandidates = $passageHitsPerPage > 0 && $pageCandidates->count() > $passageHitsPerPage
            ? DriveContentSearchCandidates::fromCandidates(array_slice($pageCandidates->getElements(), 0, $passageHitsPerPage))
            : $pageCandidates;
        if ($passageCandidates !== $pageCandidates) {
            static::markPassagesOmitted(DriveContentSearchCandidates::fromCandidates(array_slice($pageCandidates->getElements(), $passageHitsPerPage)), $driveContentSearchRun->currentBlobsByNodeId, DriveContentSearchHit::PASSAGE_OMITTED_REASON_PAGE_LIMIT);
        }
        $driveBlobDocumentTexts = $this->addPassagesOfPage($passageCandidates, $driveContentSearchRun->currentBlobsByNodeId);
        $this->addCaptionMatchesOfPage($pageCandidates, $query);
        $passagesMilliseconds = static::findElapsedMilliseconds($phaseStartedAt);
        $rankingMilliseconds = static::findElapsedMilliseconds($startedAt) - $passagesMilliseconds;
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->passageOmittedReason === DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET) {
                $driveContentSearchPage->skippedStages[] = DriveSearchService::SKIPPED_STAGE_PASSAGES;
                break;
            }
        }
        // past the enrichment budget of the ranking, or past the request's deadline, the page comes without further
        // matches and matched sentences (the ranking, the cut and the passages above ran)
        $isWithinBudget = !static::isEnrichmentBudgetSpent($rankingMilliseconds) && !$this->isSearchDeadlineSpent();
        if (!$isWithinBudget) {
            $driveContentSearchPage->skippedStages = [...$driveContentSearchPage->skippedStages, DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES, DriveSearchService::SKIPPED_STAGE_MEANING_SENTENCES];
        }
        $phaseStartedAt = hrtime(true);
        if ($isWithinBudget) {
            $this->addFurtherMatchesOfPage($pageCandidates, $driveContentSearchRun, $driveBlobDocumentTexts);
            if ($driveContentSearchRun->isFurtherMatchTextNotReadInTime) {
                $driveContentSearchPage->skippedStages[] = DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES;
            }
        }
        $furtherMilliseconds = static::findElapsedMilliseconds($phaseStartedAt);
        $phaseStartedAt = hrtime(true);
        if ($isWithinBudget) {
            $this->addMeaningSentencesOfPage($pageCandidates, $driveContentSearchRun);
        }
        $meaningSentenceMilliseconds = static::findElapsedMilliseconds($phaseStartedAt);
        if ($driveContentSearchRun->isMeaningSearchAvailable) {
            $this->markHitsWithOwedMeaning($pageCandidates, $driveContentSearchPage);
        }
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveContentSearchPage->hits->add($driveContentSearchHit);
        }
        $totalMilliseconds = static::findElapsedMilliseconds($startedAt);
        $driveContentSearchPage->enrichmentMilliseconds = $passagesMilliseconds + $furtherMilliseconds + $meaningSentenceMilliseconds;
        $driveContentSearchPage->phaseTimings = $driveContentSearchRun->phaseTimings . ' passages=' . $passagesMilliseconds . ' further=' . $furtherMilliseconds
            . ' sentences=' . $meaningSentenceMilliseconds . ' total=' . $totalMilliseconds;
        $this->logPhaseTimings($driveContentSearchPage, $totalMilliseconds, $driveContentSearchRun->candidates->count());
        return $driveContentSearchPage;
    }

    /**
     * Which hits of the page still wait for meaning vectors of their passages (one index read for the page): a file
     * whose text passages are owed by a backlog is found by meaning through its name and facts only and ranks lower
     * than it will. Sets {@see DriveContentSearchHit::$isMeaningPending} and the page's count; leaves both null when
     * the engine cannot tell or fails (never an error).
     */
    protected function markHitsWithOwedMeaning(DriveContentSearchCandidates $pageCandidates, DriveContentSearchPage $driveContentSearchPage): void
    {
        $driveNodeIds = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveNodeIds[] = $driveContentSearchCandidate->hit->driveNodeId;
        }
        if ($driveNodeIds === []) {
            $driveContentSearchPage->meaningPendingFileCount = 0;
            return;
        }
        try {
            $driveContentIndex = $this->getDriveContentIndexService()->createContentIndex(DriveContentIndexSettings::fromConfig(), DriveContentIndexService::SEARCH_ENGINE_TIMEOUT_SECONDS);
            if (!$driveContentIndex instanceof DriveMeaningBacklogReader) {
                return;
            }
            $owingNodeIds = array_flip($driveContentIndex->findNodeIdsWithOwedMeaningVectors($driveNodeIds));
        } catch (Throwable) {
            return;
        }
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchCandidate->hit->isMeaningPending = isset($owingNodeIds[$driveContentSearchCandidate->hit->driveNodeId]);
        }
        $driveContentSearchPage->meaningPendingFileCount = count($owingNodeIds);
    }

    /**
     * How many hits a content search finds above the quality cut in the given spaces (a place's counter, without its
     * page): the candidates of one run at the largest candidate limit; `isAtLeast` when a ranking stopped at that
     * limit. Null when the content search is not available here.
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @param string[] $translatedTerms
     */
    public function countContentHits(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, array $translatedTerms = [], ?DriveQueryEmbedding $sharedQueryEmbedding = null): ?DriveContentSearchRun
    {
        return $this->runCandidateSearch($query, $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, self::MAX_CANDIDATES, $translatedTerms, $sharedQueryEmbedding);
    }

    /**
     * One run over a content search's candidates: names and index (words, meaning), fused, accepted by PostgreSQL,
     * classified, the quality cut marked, sorted (above the cut first, then rank class, then fused score). Null when
     * the content search is not available or the index does not answer.
     *
     * `$translatedTerms` are the host's translations of a short query (the drive service has no language model): their
     * words are searched in the names and the index like the query's own, and a file they find that the query's own
     * words do not (or only by meaning or some words) is ranked TRANSLATED_WORDS, below the literal classes and above
     * meaning, with the term that found it.
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @param string[] $translatedTerms
     */
    protected function runCandidateSearch(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, int $candidateLimit, array $translatedTerms = [], ?DriveQueryEmbedding $sharedQueryEmbedding = null, ?DriveNodeListQuery $unfilteredListQuery = null): ?DriveContentSearchRun
    {
        // with a list query without the type and time filters, the candidates are gathered once without them: the
        // unfiltered run ({@see DriveContentSearchRun::$unfilteredRun}, the facets) and this run rank the same set
        $gatherListQuery = $unfilteredListQuery ?? $driveNodeListQuery;
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if (!$driveContentIndexSettings->isActive() || trim($query) === '' || $driveSpaceIds === []) {
            return null;
        }
        $startedAt = hrtime(true);
        $phaseMilliseconds = [];
        $queryTokens = DriveSparseTextEncoder::findQueryContentTokens($query);
        // the names first: they never wait for the index (a failing index still answers by name, without inContent)
        $nameRankedNodeIds = $this->findNameRankedNodeIds($query, $gatherListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, $candidateLimit);
        $phaseMilliseconds['names'] = static::findElapsedMilliseconds($startedAt);
        try {
            $driveContentIndexService = $this->getDriveContentIndexService();
            $driveContentIndex = $driveContentIndexService->createContentIndex($driveContentIndexSettings, DriveContentIndexService::SEARCH_ENGINE_TIMEOUT_SECONDS);
            $driveIndexQuery = new DriveIndexQuery();
            $driveIndexQuery->tenantId = $driveContentIndex->getTenantId();
            $driveIndexQuery->driveSpaceIds = array_values(array_map('intval', $driveSpaceIds));
            $driveIndexQuery->belowFolderNodeId = $driveNodeListQuery->belowFolderNodeId;
            $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encodeQuery($query);
            // one query vector per request, whatever the number of spaces (and cached across calls)
            $phaseStartedAt = hrtime(true);
            // a further run of the same request (counts, facets, a spelling correction) reuses the first run's embedding
            $driveQueryEmbedding = $sharedQueryEmbedding ?? $driveContentIndexService->embedQueryWithinDeadline($query, $driveContentIndexSettings, $driveContentIndexSettings->meaningDeadlineMilliseconds / 1000);
            $phaseMilliseconds['embed'] = static::findElapsedMilliseconds($phaseStartedAt);
            $driveIndexQuery->denseVector = $driveQueryEmbedding->vector;
            $driveIndexQuery->denseScoreThreshold = $driveContentIndexSettings->denseScoreThreshold;
            $driveIndexQuery->denseHnswEf = $driveContentIndexSettings->denseSearchHnswEf;
            $driveIndexQuery->denseOversampling = $driveContentIndexSettings->denseSearchOversampling;
            $driveIndexQuery->isDenseExact = $driveContentIndexSettings->isDenseSearchExact;
            $driveIndexQuery->candidateLimit = $candidateLimit;
            $driveIndexQuery->limit = $candidateLimit;
            $phaseStartedAt = hrtime(true);
            $driveIndexHits = $driveContentIndex->query($driveIndexQuery);
            // the words each candidate holds (several content words only: one word is held or not)
            $termCountsByNodeId = count($queryTokens) > 1
                ? $driveContentIndex->findTermCountsOfNodes($driveIndexQuery, array_map([DriveSparseTextEncoder::class, 'findTermId'], $queryTokens), $candidateLimit)
                : [];
            $phaseMilliseconds['index'] = static::findElapsedMilliseconds($phaseStartedAt);
            $translatedTerms = static::normalizeTranslatedTerms($translatedTerms, $query);
            $translatedIndexHitsByNodeId = [];
            $indexTranslatedTermsByNodeId = [];
            $translatedNameRankedNodeIds = [];
            if ($translatedTerms !== []) {
                $phaseStartedAt = hrtime(true);
                // one words query per term: a file counts only when it holds EVERY word of one term as a whole word
                // (a term of several words is checked by the index's word counts), never by a word of another term
                foreach ($translatedTerms as $translatedTerm) {
                    $termTokens = DriveSparseTextEncoder::findQueryContentTokens($translatedTerm);
                    $translatedIndexQuery = clone $driveIndexQuery;
                    $translatedIndexQuery->sparseVector = DriveSparseTextEncoder::encodeQuery($translatedTerm);
                    $translatedIndexQuery->denseVector = null;
                    if ($termTokens === [] || $translatedIndexQuery->sparseVector->isEmpty()) {
                        continue;
                    }
                    $termCountsOfNodes = count($termTokens) > 1
                        ? $driveContentIndex->findTermCountsOfNodes($translatedIndexQuery, array_map([DriveSparseTextEncoder::class, 'findTermId'], $termTokens), $candidateLimit)
                        : null;
                    foreach ($driveContentIndex->query($translatedIndexQuery)->getElements() as $translatedIndexHit) {
                        $translatedNodeId = $translatedIndexHit->payload->driveNodeId;
                        if (isset($translatedIndexHitsByNodeId[$translatedNodeId]) || ($termCountsOfNodes !== null && ($termCountsOfNodes[$translatedNodeId] ?? 0) < count($termTokens))) {
                            continue;
                        }
                        $translatedIndexHitsByNodeId[$translatedNodeId] = $translatedIndexHit;
                        $indexTranslatedTermsByNodeId[$translatedNodeId] = $translatedTerm;
                    }
                }
                foreach ($translatedTerms as $translatedTerm) {
                    foreach ($this->findNameRankedNodeIds($translatedTerm, $gatherListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, self::TRANSLATED_NAME_CANDIDATES) as $translatedNodeId) {
                        $translatedNameRankedNodeIds[] = $translatedNodeId;
                    }
                }
                $translatedNameRankedNodeIds = array_values(array_unique($translatedNameRankedNodeIds));
                $phaseMilliseconds['translated'] = static::findElapsedMilliseconds($phaseStartedAt);
            }
        } catch (DriveContentIndexUnavailableException $exception) {
            // the answer falls back to names and says so (INDEX_UNAVAILABLE); the cause is logged for the operator
            DDDService::instance()->getLogger()->warning('[CloudDrive] content search did not answer, names only: ' . substr($exception->getMessage(), 0, 300));
            return null;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] content search failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->indexQuery = $driveIndexQuery;
        $driveContentSearchRun->isMeaningSearchAvailable = $driveIndexQuery->denseVector !== null;
        $driveContentSearchRun->meaningSkipped = $driveQueryEmbedding->isSkipped();
        $driveContentSearchRun->meaningSkippedReason = $driveQueryEmbedding->skippedReason;
        $driveContentSearchRun->queryEmbedding = $driveQueryEmbedding;
        $driveContentSearchRun->queryTokens = $queryTokens;
        $driveContentSearchRun->isCandidateLimitReached = $driveIndexHits->count() >= $candidateLimit || count($nameRankedNodeIds) >= min($candidateLimit, DriveNodesService::MAX_LIST_LIMIT);
        $indexHitsByNodeId = [];
        foreach ($driveIndexHits->getElements() as $driveIndexHit) {
            $indexHitsByNodeId[$driveIndexHit->payload->driveNodeId] = $driveIndexHit;
        }
        $fusedScores = static::fuseRanks(array_keys($indexHitsByNodeId), $nameRankedNodeIds, $driveContentIndexSettings->contentWeight, $driveContentIndexSettings->nameWeight);
        // the translations' hits: after the query's own in the fused order (half their fused score), each once
        $translatedNodeIdSet = array_flip([...array_keys($translatedIndexHitsByNodeId), ...$translatedNameRankedNodeIds]);
        foreach (static::fuseRanks(array_keys($translatedIndexHitsByNodeId), $translatedNameRankedNodeIds, $driveContentIndexSettings->contentWeight, $driveContentIndexSettings->nameWeight) as $translatedNodeId => $translatedScore) {
            $fusedScores[$translatedNodeId] ??= $translatedScore / 2;
        }
        arsort($fusedScores);
        $driveContentSearchRun->translatedTokens = $translatedTerms !== [] ? DriveSparseTextEncoder::findQueryContentTokens(implode(' ', $translatedTerms)) : [];
        $phaseStartedAt = hrtime(true);
        $acceptedNodesById = $this->findAcceptedNodesById(array_keys($fusedScores), $gatherListQuery, $driveSpaceIds, $includeSystemOfSpaceIds);
        $driveContentSearchRun->currentBlobsByNodeId = $this->findCurrentBlobsOfNodes(array_values(array_unique([...array_keys($indexHitsByNodeId), ...array_keys($translatedIndexHitsByNodeId)])));
        $unfilteredRun = null;
        if ($unfilteredListQuery !== null) {
            $unfilteredRun = clone $driveContentSearchRun;
            $unfilteredRun->candidates = new DriveContentSearchCandidates();
            $unfilteredRun->acceptedNodes = new DriveNodes();
            $unfilteredRun->candidateLimit = $candidateLimit;
            $unfilteredAcceptedNodesById = $acceptedNodesById;
            // the filtered run's nodes: the gathered ones that pass the type and time filters (one query by id)
            $acceptedNodesById = $acceptedNodesById === [] ? [] : $this->findAcceptedNodesById(array_keys($acceptedNodesById), $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds);
        }
        $phaseMilliseconds['accept'] = static::findElapsedMilliseconds($phaseStartedAt);
        $phaseStartedAt = hrtime(true);
        $nameRankedNodeIdSet = array_flip($nameRankedNodeIds);
        $foldedQuery = DriveNode::foldName($query);
        // classify, cut and sort the accepted candidates into a run (twice with an unfiltered run: the same set)
        $isQuestion = static::isQuestionQuery($query);
        $rankAcceptedCandidates = function (DriveContentSearchRun $driveContentSearchRun, array $acceptedNodesById) use ($isQuestion, $fusedScores, $indexHitsByNodeId, $nameRankedNodeIdSet, $translatedNodeIdSet, $translatedIndexHitsByNodeId, $translatedNameRankedNodeIds, $indexTranslatedTermsByNodeId, $translatedTerms, $termCountsByNodeId, $queryTokens, $foldedQuery, $driveContentIndexSettings): void {
            $driveContentSearchCandidates = $driveContentSearchRun->candidates;
            $descriptionBlobIdsByNodeId = [];
            foreach ($fusedScores as $driveNodeId => $fusedScore) {
                $driveNode = $acceptedNodesById[$driveNodeId] ?? null;
                if ($driveNode === null) {
                    continue;
                }
                $driveIndexHit = $indexHitsByNodeId[$driveNodeId] ?? null;
                // a hit from an older version (the index not yet caught up) counts only when its name matched
                if ($driveIndexHit !== null && ($driveContentSearchRun->currentBlobsByNodeId[$driveNodeId] ?? null)?->id !== $driveIndexHit->payload->driveBlobId) {
                    $driveIndexHit = null;
                }
                $meaningSimilarity = $driveIndexHit !== null && $driveIndexHit->isDenseMatch ? round($driveIndexHit->denseScore, 4) : null;
                $isNameHit = isset($nameRankedNodeIdSet[$driveNodeId]);
                $isTranslatedHit = isset($translatedNodeIdSet[$driveNodeId]);
                if ($driveIndexHit === null && !$isNameHit && !$isTranslatedHit) {
                    continue;
                }
                $wordCoverage = static::findWordCoverage($driveIndexHit, count($queryTokens), $termCountsByNodeId[$driveNodeId] ?? null);
                $rankClass = static::findRankClass($driveNode, $isNameHit, $driveIndexHit, $foldedQuery, count($queryTokens), $wordCoverage);
                $translatedTerm = null;
                if ($isTranslatedHit && in_array($rankClass, [null, DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchHit::RANK_CLASS_SOME_WORDS], true)) {
                    $translatedIndexHit = $translatedIndexHitsByNodeId[$driveNodeId] ?? null;
                    if ($translatedIndexHit !== null && ($driveContentSearchRun->currentBlobsByNodeId[$driveNodeId] ?? null)?->id !== $translatedIndexHit->payload->driveBlobId) {
                        $translatedIndexHit = null;
                    }
                    // a name holds a translation only as whole words, like ALL_WORDS ("ear" is no hit of "feel-fear.png")
                    $isTranslatedNameHit = in_array($driveNodeId, $translatedNameRankedNodeIds, true) && static::findTermHeldAsWords((string)$driveNode->name, $translatedTerms) !== null;
                    if ($translatedIndexHit !== null || $isTranslatedNameHit) {
                        $rankClass = DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS;
                        $translatedTerm = static::findTranslatedTermOfNode($driveNode, $translatedTerms) ?? ($translatedIndexHit !== null ? ($indexTranslatedTermsByNodeId[$driveNodeId] ?? null) : null);
                        // the passage of the translation's words when the query's own words found none
                        if ($translatedIndexHit !== null && ($driveIndexHit === null || !$driveIndexHit->isSparseMatch)) {
                            $driveIndexHit = $translatedIndexHit;
                        }
                        $wordCoverage = 1.0;
                    }
                }
                if ($rankClass === null) {
                    continue;
                }
                $isPartialWordMatch = false;
                $foldedDescription = DriveNode::foldName((string)$driveNode->description . ' ' . str_replace(',', ' ', (string)$driveNode->tags));
                // words held only by the description or tags (a stored generation prompt), not by the name, the text or a
                // machine caption: a class of its own below them
                if (in_array($rankClass, [DriveContentSearchHit::RANK_CLASS_PHRASE, DriveContentSearchHit::RANK_CLASS_ALL_WORDS], true) && !$isNameHit
                    && static::isFactsOnlyWordsHit($driveNode, $driveIndexHit, $queryTokens) && static::holdsTokensAsParts($foldedDescription, $queryTokens)) {
                    $rankClass = DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS;
                    $isPartialWordMatch = !static::holdsWholeWords($foldedDescription, $queryTokens);
                    // the machine caption may hold the words too (the facts point indexes it): checked after the loop
                    if ($driveIndexHit?->payload->driveBlobId !== null) {
                        $descriptionBlobIdsByNodeId[$driveNodeId] = (int)$driveIndexHit->payload->driveBlobId;
                    }
                    // field-length normalisation: a long description (a stored generation prompt) counts less than a short one
                    $fusedScore = $fusedScore / (1.0 + log(1.0 + mb_strlen((string)$driveNode->description) / self::DESCRIPTION_LENGTH_NORM_CHARACTERS));
                }
                if ($translatedTerm === null && !$isNameHit && static::isFactsMeaningOnlyHit($driveIndexHit) && $driveIndexHit->denseScore < $driveContentIndexSettings->factsMeaningScoreFloor) {
                    continue;
                }
                $driveContentSearchHit = new DriveContentSearchHit();
                $driveContentSearchHit->driveNodeId = $driveNodeId;
                $driveContentSearchHit->score = $fusedScore;
                $driveContentSearchHit->rankClass = $rankClass;
                $driveContentSearchHit->isPartialWordMatch = $isPartialWordMatch;
                $driveContentSearchHit->meaningSimilarity = $meaningSimilarity;
                $driveContentSearchHit->matchedBy = match (true) {
                    $translatedTerm !== null || $rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS => DriveContentSearchHit::MATCHED_BY_TRANSLATION,
                    $isNameHit && in_array($rankClass, [DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], true) => DriveContentSearchHit::MATCHED_BY_NAME,
                    // the meaning found it; the query's words it holds are too few for a words class
                    $rankClass === DriveContentSearchHit::RANK_CLASS_MEANING => DriveContentSearchHit::MATCHED_BY_MEANING,
                    default => static::findMatchedBy($driveIndexHit),
                };
                $driveContentSearchHit->translatedTerm = $rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS ? ($translatedTerm ?? ($translatedTerms[0] ?? null)) : null;
                $driveContentSearchHit->matchedPart = static::findMatchedPart($driveIndexHit);
                $driveContentSearchCandidate = DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, $wordCoverage);
                $driveContentSearchCandidates->add($driveContentSearchCandidate);
                $driveContentSearchRun->acceptedNodes->add($driveNode);
            }
            $this->restoreCaptionWordHits($driveContentSearchCandidates, $descriptionBlobIdsByNodeId, $queryTokens, $fusedScores);
            $driveContentSearchRun->isQuestion = $isQuestion;
            static::markQualityCutOfRun($driveContentSearchRun, $driveContentIndexSettings);
            static::sortRankedCandidates($driveContentSearchCandidates, array_flip(array_keys($fusedScores)));
        };
        $rankAcceptedCandidates($driveContentSearchRun, $acceptedNodesById);
        if ($unfilteredRun !== null) {
            $rankAcceptedCandidates($unfilteredRun, $unfilteredAcceptedNodesById);
            $driveContentSearchRun->unfilteredRun = $unfilteredRun;
        }
        $phaseMilliseconds['rank'] = static::findElapsedMilliseconds($phaseStartedAt);
        $driveContentSearchRun->candidateLimit = $candidateLimit;
        $driveContentSearchRun->phaseTimings = implode(' ', array_map(static fn (string $phase, int $milliseconds): string => $phase . '=' . $milliseconds, array_keys($phaseMilliseconds), $phaseMilliseconds));
        return $driveContentSearchRun;
    }

    /**
     * Further passages of the page's word hits in the same file (`search.furtherMatchesPerHit`, 0 = off): the other
     * places of the query's words (a translation hit: its term's) in the stored text the page loaded for the passage,
     * other pages first, the shown passage left out. No index query (one per page took up to 1.1 s in the field); a hit
     * found by meaning only gets none (its matched sentence says why it is there). Never an error.
     */
    protected function addFurtherMatchesOfPage(DriveContentSearchCandidates $pageCandidates, DriveContentSearchRun $driveContentSearchRun, ?DriveBlobDocumentTexts $driveBlobDocumentTexts): void
    {
        $furtherMatchesPerHit = (int)(static::readSearchSetting('furtherMatchesPerHit') ?? 3);
        if ($furtherMatchesPerHit < 1 || !class_exists(DriveSearchPassages::class)) {
            return;
        }
        $driveBlobDocumentTexts = $this->addTextsForFurtherMatchesOfPage($pageCandidates, $driveContentSearchRun, $driveBlobDocumentTexts ?? new DriveBlobDocumentTexts());
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            $driveBlob = $driveContentSearchRun->currentBlobsByNodeId[$driveContentSearchHit->driveNodeId] ?? null;
            $driveDocumentText = $driveBlob !== null ? $driveBlobDocumentTexts->findTextOfBlob((int)$driveBlob->id) : null;
            if ($driveContentSearchHit->passagePointId === null || $driveIndexHit === null || !$driveIndexHit->isSparseMatch
                || !$driveDocumentText instanceof DriveDocumentText || !$driveDocumentText->isReady()) {
                continue;
            }
            $searchTokens = $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS && $driveContentSearchHit->translatedTerm !== null
                ? DriveSparseTextEncoder::findQueryContentTokens($driveContentSearchHit->translatedTerm)
                : $driveContentSearchRun->queryTokens;
            $shownStart = (int)$driveIndexHit->payload->textStart;
            $shownEnd = $shownStart + (int)$driveIndexHit->payload->textLength;
            $furtherMatches = static::findFurtherMatchesInText($driveDocumentText, $searchTokens, $shownStart, $shownEnd, $furtherMatchesPerHit, (string)$driveContentSearchHit->passage, $driveIndexHit->payload->family);
            $driveContentSearchHit->furtherMatches = $furtherMatches->count() > 0 ? $furtherMatches : null;
        }
    }

    /** `settings.search.furtherMatchesBudgetMilliseconds` when not set */
    public const int DEFAULT_FURTHER_MATCHES_BUDGET_MILLISECONDS = 300;

    /**
     * The time the further matches get to read the stored texts the passages did not read (a hit whose passage came
     * from its window, 3.20.0; from 3.20.1 in the passages' round, {@see findBlobsForFurtherMatchesOfPage()}):
     * `settings.search.furtherMatchesBudgetMilliseconds` (default
     * {@see DEFAULT_FURTHER_MATCHES_BUDGET_MILLISECONDS}; 0 = further matches only from texts the passages read)
     */
    public static function findFurtherMatchesBudgetMilliseconds(): int
    {
        return max(0, (int)(static::readSearchSetting('furtherMatchesBudgetMilliseconds') ?? self::DEFAULT_FURTHER_MATCHES_BUDGET_MILLISECONDS));
    }

    /**
     * The stored texts the page's word hits need for their further matches: the ones the passages' round read (from
     * 3.20.1 also the further matches' own, {@see findBlobsForFurtherMatchesOfPage()}) and the others, which that round
     * did not cover (e.g. the passages' time was already spent), read now (up to `search.passageTextMaxBytes` each)
     * within `search.furtherMatchesBudgetMilliseconds` and the request's deadline. A text the round did not read in time
     * gets no second try. A text not read in time costs its hit the further matches only
     * ({@see DriveContentSearchRun::$isFurtherMatchTextNotReadInTime}).
     */
    protected function addTextsForFurtherMatchesOfPage(DriveContentSearchCandidates $pageCandidates, DriveContentSearchRun $driveContentSearchRun, DriveBlobDocumentTexts $driveBlobDocumentTexts): DriveBlobDocumentTexts
    {
        $budgetMilliseconds = static::findFurtherMatchesBudgetMilliseconds();
        if ($budgetMilliseconds < 1) {
            return $driveBlobDocumentTexts;
        }
        $blobsToRead = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            $driveBlob = $driveContentSearchRun->currentBlobsByNodeId[$driveContentSearchHit->driveNodeId] ?? null;
            if ($driveContentSearchHit->passagePointId === null || $driveIndexHit === null || !$driveIndexHit->isSparseMatch || $driveBlob === null
                || $driveBlobDocumentTexts->findTextOfBlob((int)$driveBlob->id) !== null) {
                continue;
            }
            if ($driveBlobDocumentTexts->isTextOfBlobNotReadInTime((int)$driveBlob->id)) {
                // read in the passages' round and not in time: no second try
                $driveContentSearchRun->isFurtherMatchTextNotReadInTime = true;
                continue;
            }
            $blobsToRead[(int)$driveBlob->id] = $driveBlob;
        }
        if ($blobsToRead === []) {
            return $driveBlobDocumentTexts;
        }
        $deadlineAtNanoseconds = hrtime(true) + $budgetMilliseconds * 1_000_000;
        if ($this->searchDeadlineAtNanoseconds !== null) {
            $deadlineAtNanoseconds = min($deadlineAtNanoseconds, $this->searchDeadlineAtNanoseconds - self::SEARCH_DEADLINE_RESERVE_MILLISECONDS * 1_000_000);
        }
        if (hrtime(true) >= $deadlineAtNanoseconds) {
            $driveContentSearchRun->isFurtherMatchTextNotReadInTime = true;
            return $driveBlobDocumentTexts;
        }
        $readTexts = $this->getDriveDocumentTextService()->findTextsOfBlobsWithinDeadline(array_values($blobsToRead), $deadlineAtNanoseconds, static::findPassageTextMaxBytes());
        foreach ($readTexts->getElements() as $driveBlobDocumentText) {
            $driveBlobDocumentTexts->add($driveBlobDocumentText);
        }
        if ($readTexts->notReadInTimeBlobIds !== []) {
            $driveContentSearchRun->isFurtherMatchTextNotReadInTime = true;
        }
        return $driveBlobDocumentTexts;
    }

    /** Places of the query's words a text may offer as further matches, at most this many read before choosing */
    public const int MAX_FURTHER_MATCH_PLACES = 40;

    /**
     * The further passages of a document: the places of the words (a word starting with a token, folded: case and
     * accents aside) outside the shown passage (`$shownStart` to `$shownEnd`, characters of the joined text), one per
     * passage window, other pages before the shown passage's page, then in text order; at most `$maxMatches`
     *
     * @param string[] $foldedTokens
     */
    public static function findFurtherMatchesInText(DriveDocumentText $driveDocumentText, array $foldedTokens, int $shownStart, int $shownEnd, int $maxMatches, string $shownPassage = '', ?string $family = null): DriveSearchPassages
    {
        $furtherMatches = new DriveSearchPassages();
        $pattern = static::buildFoldedTokensPattern($foldedTokens);
        $joinedText = $driveDocumentText->getJoinedText();
        if ($pattern === null || $maxMatches < 1 || $joinedText === '' || preg_match_all($pattern, $joinedText, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $furtherMatches;
        }
        $hasPages = count($driveDocumentText->pageTexts) > 1;
        $shownPage = $hasPages ? $driveDocumentText->findPageOfOffset($shownStart) : null;
        $places = [];
        $previousByteOffset = 0;
        $previousCharacterOffset = 0;
        foreach (array_slice($matches[0], 0, self::MAX_FURTHER_MATCH_PLACES * 4) as [, $byteOffset]) {
            // characters of the joined text, counted from the previous place (one pass over the text)
            $characterOffset = $previousCharacterOffset + mb_strlen(substr($joinedText, $previousByteOffset, $byteOffset - $previousByteOffset));
            $previousByteOffset = $byteOffset;
            $previousCharacterOffset = $characterOffset;
            if ($characterOffset >= $shownStart && $characterOffset < $shownEnd) {
                continue;
            }
            $places[] = $characterOffset;
            if (count($places) >= self::MAX_FURTHER_MATCH_PLACES) {
                break;
            }
        }
        $pagesOfPlaces = [];
        foreach ($places as $characterOffset) {
            $pagesOfPlaces[$characterOffset] = $hasPages ? $driveDocumentText->findPageOfOffset($characterOffset) : null;
        }
        // other pages first (a page's first place), then the rest in text order
        usort($places, static fn (int $first, int $second): int => [$pagesOfPlaces[$first] === $shownPage, $first] <=> [$pagesOfPlaces[$second] === $shownPage, $second]);
        $usedPages = [];
        $takenWindows = [[$shownStart, $shownEnd]];
        $halfWindow = intdiv(self::PASSAGE_CHARACTERS, 2);
        foreach ([true, false] as $isFirstOfPageOnly) {
            foreach ($places as $characterOffset) {
                if ($furtherMatches->count() >= $maxMatches) {
                    break 2;
                }
                $page = $pagesOfPlaces[$characterOffset];
                if ($isFirstOfPageOnly && $page !== null && isset($usedPages[$page])) {
                    continue;
                }
                // inside the place's page: a passage never runs into the next page
                $pageStart = $page !== null ? (int)$driveDocumentText->findPageStartOffset($page) : 0;
                $pageEnd = $page !== null ? (int)$driveDocumentText->findPageEndOffset($page) : PHP_INT_MAX;
                $windowStart = max($pageStart, $characterOffset - $halfWindow);
                $windowEnd = min($pageEnd, $windowStart + self::PASSAGE_CHARACTERS);
                foreach ($takenWindows as [$takenStart, $takenEnd]) {
                    if ($characterOffset >= $takenStart && $characterOffset < $takenEnd) {
                        continue 2;
                    }
                }
                $passageText = $driveDocumentText->findPassage($windowStart, $windowEnd - $windowStart, self::PASSAGE_CHARACTERS);
                if ($passageText === '' || $passageText === $shownPassage) {
                    continue;
                }
                $takenWindows[] = [$windowStart, $windowEnd];
                if ($page !== null) {
                    $usedPages[$page] = true;
                }
                $driveSearchPassage = new DriveSearchPassage();
                $driveSearchPassage->passage = $passageText;
                $driveSearchPassage->page = $page;
                $driveSearchPassage->pageKind = $page !== null ? static::findPageKind($family) : null;
                $driveSearchPassage->line = !$hasPages ? $driveDocumentText->findLineOfOffset($characterOffset) : null;
                $driveSearchPassage->highlights = static::findPatternWordRanges($passageText, $pattern);
                $furtherMatches->add($driveSearchPassage);
            }
        }
        return $furtherMatches;
    }

    /**
     * A case-insensitive pattern of words starting with one of the folded tokens, accents allowed where the token has
     * the bare letter (`fruhling` finds "Frühling", `strasse` "Straße"); null without a token
     *
     * @param string[] $foldedTokens
     */
    public static function buildFoldedTokensPattern(array $foldedTokens): ?string
    {
        $accentedLetters = ['a' => 'aàáâãäåā', 'c' => 'cçč', 'e' => 'eèéêëē', 'i' => 'iìíîïī', 'n' => 'nñ', 'o' => 'oòóôõöøō', 's' => 'sšś', 'u' => 'uùúûüū', 'y' => 'yýÿ', 'z' => 'zžź'];
        $alternatives = [];
        foreach ($foldedTokens as $foldedToken) {
            $foldedToken = (string)preg_replace('/[^a-z0-9]+/', '', strtolower((string)$foldedToken));
            if ($foldedToken === '') {
                continue;
            }
            $tokenPattern = '';
            $letters = str_split($foldedToken);
            for ($index = 0; $index < count($letters); $index++) {
                if ($letters[$index] === 's' && ($letters[$index + 1] ?? null) === 's') {
                    $tokenPattern .= '(?:ss|ß)';
                    $index++;
                    continue;
                }
                $tokenPattern .= isset($accentedLetters[$letters[$index]]) ? '[' . $accentedLetters[$letters[$index]] . ']' : preg_quote($letters[$index], '/');
            }
            $alternatives[] = $tokenPattern;
        }
        return $alternatives !== [] ? '/(?<![\p{L}\p{N}])(?:' . implode('|', array_unique($alternatives)) . ')[\p{L}\p{N}]*/iu' : null;
    }

    /**
     * The words of a text the pattern of {@see buildFoldedTokensPattern()} matches, as ranges in UTF-16 code units (as
     * {@see DriveTextRanges::findWordRanges()}, which folds every word and costs about 5 ms per passage)
     */
    public static function findPatternWordRanges(string $text, string $pattern): DriveTextRanges
    {
        $driveTextRanges = new DriveTextRanges();
        if ($text === '' || preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $driveTextRanges;
        }
        foreach ($matches[0] as [$word, $byteOffset]) {
            $driveTextRange = DriveTextRange::create(DriveTextRanges::countUtf16CodeUnits(substr($text, 0, $byteOffset)), DriveTextRanges::countUtf16CodeUnits($word));
            $driveTextRanges->add($driveTextRange);
        }
        return $driveTextRanges;
    }

    /**
     * The sentence of each meaning hit's passage closest to the query (`meaningMatchText`, its place in the passage):
     * the sentences of the page's meaning passages embedded in ONE call of the query embedder within
     * `search.meaningMatchDeadlineMilliseconds` (0 = off), compared with the query vector by cosine. Skipped without a
     * query vector, for an embedder outside the cluster (the passages stay inside), and past the deadline.
     */
    protected function addMeaningSentencesOfPage(DriveContentSearchCandidates $pageCandidates, DriveContentSearchRun $driveContentSearchRun): void
    {
        $deadlineMilliseconds = (int)(static::readSearchSetting('meaningMatchDeadlineMilliseconds') ?? 300);
        $queryVector = $driveContentSearchRun->indexQuery?->denseVector;
        if ($deadlineMilliseconds <= 0 || $queryVector === null) {
            return;
        }
        $sentenceTexts = [];
        $sentenceOwners = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING || $driveContentSearchHit->meaningMatchText !== null || $driveContentSearchHit->passage === null) {
                continue;
            }
            foreach (static::splitIntoSentences($driveContentSearchHit->passage) as $sentence) {
                if (count($sentenceTexts) >= self::MAX_MEANING_SENTENCES) {
                    break 2;
                }
                $sentenceTexts[] = $sentence;
                $sentenceOwners[] = $driveContentSearchHit;
            }
        }
        if ($sentenceTexts === []) {
            return;
        }
        $pauseCacheKey = null;
        try {
            $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
            $pauseCacheKey = self::MEANING_SENTENCES_PAUSE_KEY_PREFIX . DriveContentIndexService::buildEmbedderRateKey(DriveContentIndexSettings::findQueryEmbedderUrl(), $driveContentIndexSettings->getEmbeddingProfileKey());
            if (Cache::instance()->get($pauseCacheKey)) {
                return;
            }
            $driveTextEmbedder = $this->getDriveContentIndexService()->createQueryTextEmbedder($driveContentIndexSettings);
            if ($driveTextEmbedder === null || $driveTextEmbedder->isLeavingCluster()) {
                return;
            }
            $sentenceVectors = $driveTextEmbedder->embedTexts(array_map(static fn (string $sentence): string => $driveContentIndexSettings->documentPrefix . $sentence, $sentenceTexts), $deadlineMilliseconds / 1000);
        } catch (Throwable $throwable) {
            // past the deadline or a failing embedder: the hits keep their passage without the sentence, and the step
            // pauses (an aborted call still occupies the embedder the query vectors need)
            $this->pauseMeaningSentences($pauseCacheKey, count($sentenceTexts), $deadlineMilliseconds, $throwable);
            return;
        }
        $bestSimilarities = [];
        foreach ($sentenceTexts as $sentenceIndex => $sentence) {
            $sentenceVector = $sentenceVectors[$sentenceIndex] ?? null;
            if (!is_array($sentenceVector)) {
                continue;
            }
            $driveContentSearchHit = $sentenceOwners[$sentenceIndex];
            $similarity = static::findCosineSimilarity($queryVector, $sentenceVector);
            $ownerKey = spl_object_id($driveContentSearchHit);
            if (!isset($bestSimilarities[$ownerKey]) || $similarity > $bestSimilarities[$ownerKey]) {
                $bestSimilarities[$ownerKey] = $similarity;
                static::setMeaningMatchInPassage($driveContentSearchHit, $sentence);
            }
        }
    }

    /** Pauses the matched-sentence step for {@see MEANING_SENTENCES_PAUSE_SECONDS}; logs the cause once per pause */
    protected function pauseMeaningSentences(?string $pauseCacheKey, int $sentenceCount, int $deadlineMilliseconds, Throwable $throwable): void
    {
        if ($pauseCacheKey === null) {
            return;
        }
        try {
            if (Cache::instance()->get($pauseCacheKey)) {
                return;
            }
            Cache::instance()->set($pauseCacheKey, true, self::MEANING_SENTENCES_PAUSE_SECONDS);
        } catch (Throwable) {
            return;
        }
        DDDService::instance()->getLogger()->warning(sprintf(
            '[CloudDrive] the matched sentence of meaning hits is paused for %d s: %d sentences did not come within %d ms from the query embedder (%s)',
            self::MEANING_SENTENCES_PAUSE_SECONDS,
            $sentenceCount,
            $deadlineMilliseconds,
            substr($throwable->getMessage(), 0, 300)
        ));
    }

    /** The meaning match of a hit and its place in the hit's passage (UTF-16 code units, the unit of the highlights) */
    public static function setMeaningMatchInPassage(DriveContentSearchHit $driveContentSearchHit, string $sentence): void
    {
        $driveContentSearchHit->meaningMatchText = $sentence;
        $characterStart = $driveContentSearchHit->passage !== null ? mb_strpos($driveContentSearchHit->passage, $sentence) : false;
        if ($characterStart === false) {
            $driveContentSearchHit->meaningMatchStart = null;
            $driveContentSearchHit->meaningMatchLength = null;
            return;
        }
        $driveContentSearchHit->meaningMatchStart = DriveTextRanges::countUtf16CodeUnits(mb_substr((string)$driveContentSearchHit->passage, 0, $characterStart));
        $driveContentSearchHit->meaningMatchLength = DriveTextRanges::countUtf16CodeUnits($sentence);
    }

    /**
     * The sentences of a passage (split after `.`, `!`, `?`, `…` and at line ends; at least
     * {@see MIN_MEANING_SENTENCE_CHARACTERS} characters each, shorter ones joined to the next)
     *
     * @return string[]
     */
    public static function splitIntoSentences(string $passage): array
    {
        $sentences = [];
        $pending = '';
        foreach (preg_split('/(?<=[.!?…])\s+|\R+/u', trim($passage)) ?: [] as $part) {
            $pending = trim($pending === '' ? $part : $pending . ' ' . $part);
            if (mb_strlen($pending) >= self::MIN_MEANING_SENTENCE_CHARACTERS) {
                $sentences[] = $pending;
                $pending = '';
            }
        }
        if ($pending !== '') {
            if ($sentences !== [] && mb_strlen($pending) < self::MIN_MEANING_SENTENCE_CHARACTERS) {
                $sentences[count($sentences) - 1] .= ' ' . $pending;
            } else {
                $sentences[] = $pending;
            }
        }
        return $sentences;
    }

    /**
     * @param float[] $firstVector
     * @param float[] $secondVector
     */
    public static function findCosineSimilarity(array $firstVector, array $secondVector): float
    {
        $dotProduct = 0.0;
        $firstNorm = 0.0;
        $secondNorm = 0.0;
        foreach (array_values($firstVector) as $index => $firstValue) {
            $secondValue = (float)($secondVector[$index] ?? 0.0);
            $dotProduct += $firstValue * $secondValue;
            $firstNorm += $firstValue * $firstValue;
            $secondNorm += $secondValue * $secondValue;
        }
        return $firstNorm > 0.0 && $secondNorm > 0.0 ? $dotProduct / (sqrt($firstNorm) * sqrt($secondNorm)) : 0.0;
    }

    /**
     * Whether a words hit (ALL_WORDS, PHRASE) holds the query's words only in its facts point (description, tags,
     * path) and not in its name: the index point that found it is the facts point and the name lacks a word.
     *
     * @param string[] $queryTokens
     */
    public static function isFactsOnlyWordsHit(DriveNode $driveNode, ?DriveIndexHit $driveIndexHit, array $queryTokens): bool
    {
        if ($driveIndexHit === null || $driveIndexHit->payload->kind !== DriveIndexPointPayload::KIND_FACTS || $queryTokens === []) {
            return false;
        }
        $nameTokens = array_flip(DriveSparseTextEncoder::tokenize((string)$driveNode->name));
        foreach ($queryTokens as $queryToken) {
            if (!isset($nameTokens[$queryToken])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a folded text holds every token, as a word or inside one ("hand" in "hand-drawn")
     *
     * @param string[] $tokens
     */
    public static function holdsTokensAsParts(string $foldedText, array $tokens): bool
    {
        if ($tokens === []) {
            return false;
        }
        foreach ($tokens as $token) {
            if ($token === '' || !str_contains($foldedText, $token)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a folded text holds every token as a whole word: not as a part of a compound joined by `-` or `_`
     * ("hand" is no whole word of "hand-drawn"). The index splits compounds into their parts, so this check tells a
     * part from the word.
     *
     * @param string[] $tokens
     */
    public static function holdsWholeWords(string $foldedText, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (preg_match('/(?<![\p{L}\p{N}_-])' . preg_quote($token, '/') . '(?![\p{L}\p{N}_-])/u', $foldedText) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** A term folded (lower case, transliterated) without spaces, hyphens, underscores and other separators */
    public static function foldTermWithoutSeparators(string $term): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', DriveNode::foldName($term));
    }

    /**
     * The quality cut of a run's candidates (when `qualityCut` is enabled), every rule in order; sets the run's
     * `isQualityCutApplied` and `isMeaningUncertain`
     */
    public static function markQualityCutOfRun(DriveContentSearchRun $driveContentSearchRun, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        if (!$driveContentIndexSettings->isQualityCutEnabled) {
            return;
        }
        $driveContentSearchCandidates = $driveContentSearchRun->candidates;
        static::markHitsBelowQualityCut($driveContentSearchCandidates, $driveContentIndexSettings);
        static::markMeaningHitsBesideWordHitsBelowCut($driveContentSearchCandidates, $driveContentIndexSettings);
        static::markTranslatedHitsBelowCut($driveContentSearchCandidates, $driveContentIndexSettings);
        static::markSurplusSomeWordsHitsBelowCut($driveContentSearchCandidates, $driveContentIndexSettings);
        static::markMeaningCutBySimilarity($driveContentSearchCandidates);
        $driveContentSearchRun->isQualityCutApplied = true;
        $isMeaningBelowFloor = static::markMeaningHitsBelowSimilarityFloorsBelowCut($driveContentSearchCandidates, $driveContentIndexSettings, $driveContentSearchRun->queryTokens);
        $driveContentSearchRun->isMeaningUncertain = static::markUncertainMeaningHitsBelowCut($driveContentSearchCandidates, $driveContentIndexSettings, $driveContentSearchRun->isQuestion) || $isMeaningBelowFloor;
    }

    /**
     * The cut of the MEANING hits follows their similarity (3.15.3): as many stay above the cut as the rules before
     * let stay, and those are the closest ones. No MEANING hit above the cut is less similar than one below it (a rule
     * comparing with other classes could keep a file at 0.36 and cut one at 0.45). The floors and the uncertainty
     * guard run after it and cut by one similarity each.
     */
    public static function markMeaningCutBySimilarity(DriveContentSearchCandidates $driveContentSearchCandidates): void
    {
        $meaningHits = [];
        $aboveCutCount = 0;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
                $meaningHits[] = $driveContentSearchHit;
                $aboveCutCount += $driveContentSearchHit->isBelowCut ? 0 : 1;
            }
        }
        if ($aboveCutCount === 0 || $aboveCutCount === count($meaningHits)) {
            return;
        }
        usort($meaningHits, static fn (DriveContentSearchHit $first, DriveContentSearchHit $second): int => (float)($second->meaningSimilarity ?? 0.0) <=> (float)($first->meaningSimilarity ?? 0.0));
        foreach ($meaningHits as $position => $driveContentSearchHit) {
            $driveContentSearchHit->isBelowCut = $position >= $aboveCutCount;
        }
    }

    /**
     * The run of some of a run's spaces without a second search: its candidates in those spaces, cut again as a search
     * of them alone would cut them (the cut reads the best of the candidates it sees). Exact only when the run did not
     * stop at its candidate limit (a narrower search would have found candidates beyond it); the caller checks.
     *
     * @param int[] $driveSpaceIds
     */
    public static function findRunOfSpaces(DriveContentSearchRun $driveContentSearchRun, array $driveSpaceIds, DriveContentIndexSettings $driveContentIndexSettings): DriveContentSearchRun
    {
        $spaceIdSet = array_flip(array_map('intval', $driveSpaceIds));
        $spaceRun = clone $driveContentSearchRun;
        $spaceRun->candidates = new DriveContentSearchCandidates();
        $spaceRun->acceptedNodes = new DriveNodes();
        $spaceRun->unfilteredRun = null;
        $spaceRun->isMeaningUncertain = false;
        $nodesById = [];
        foreach ($driveContentSearchRun->acceptedNodes->getElements() as $driveNode) {
            $nodesById[(int)$driveNode->id] = $driveNode;
        }
        foreach ($driveContentSearchRun->candidates->getElements() as $driveContentSearchCandidate) {
            $driveNode = $nodesById[$driveContentSearchCandidate->hit->driveNodeId] ?? null;
            if ($driveNode === null || !isset($spaceIdSet[(int)$driveNode->driveSpaceId])) {
                continue;
            }
            $driveContentSearchHit = clone $driveContentSearchCandidate->hit;
            $driveContentSearchHit->isBelowCut = false;
            $spaceCandidate = DriveContentSearchCandidate::create($driveContentSearchHit, $driveContentSearchCandidate->indexHit, $driveContentSearchCandidate->wordCoverage);
            $spaceRun->candidates->add($spaceCandidate);
            $spaceRun->acceptedNodes->add($driveNode);
        }
        static::markQualityCutOfRun($spaceRun, $driveContentIndexSettings);
        return $spaceRun;
    }

    /**
     * The cut of translation hits (TRANSLATED_WORDS): beside a file found by its name (EXACT_NAME, NAME_PREFIX) every
     * one goes below the cut ("lernk" or "english-body-emotion-cards" are names, not words to translate), unless
     * `translationsBesideNameHits`; when no file matched by name or all its words, only the best
     * `translatedOnlyMaxHitsAboveCut` (by fused score) stay above it.
     */
    public static function markTranslatedHitsBelowCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $hasNameHit = false;
        $hasWordHit = false;
        $translatedHits = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->isBelowCut) {
                continue;
            }
            $hasNameHit = $hasNameHit || in_array($driveContentSearchHit->rankClass, [DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], true);
            $hasWordHit = $hasWordHit || in_array($driveContentSearchHit->rankClass, [DriveContentSearchHit::RANK_CLASS_PHRASE, DriveContentSearchHit::RANK_CLASS_ALL_WORDS], true);
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS) {
                $translatedHits[] = $driveContentSearchHit;
            }
        }
        if ($translatedHits === []) {
            return;
        }
        if ($hasNameHit && !$driveContentIndexSettings->isTranslationsBesideNameHitsKept) {
            foreach ($translatedHits as $translatedHit) {
                $translatedHit->isBelowCut = true;
            }
            return;
        }
        $maxHitsAboveCut = $driveContentIndexSettings->translatedOnlyMaxHitsAboveCut;
        if ($hasNameHit || $hasWordHit || $maxHitsAboveCut <= 0 || count($translatedHits) <= $maxHitsAboveCut) {
            return;
        }
        usort($translatedHits, static fn (DriveContentSearchHit $first, DriveContentSearchHit $second): int => $second->score <=> $first->score);
        foreach (array_slice($translatedHits, $maxHitsAboveCut) as $translatedHit) {
            $translatedHit->isBelowCut = true;
        }
    }

    /**
     * The cap of hits holding only some of the query's words (SOME_WORDS): beside a hit of any other class above the
     * cut (name, words, translation, description or meaning), only the best `someWordsMaxHitsAboveCut` (by fused
     * score) stay above it. "e-bike leasing" over all spaces found 47 files holding only "leasing" beside three
     * better hits; they are counted below the cut. With nothing better they all stay.
     */
    public static function markSurplusSomeWordsHitsBelowCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $maxHitsAboveCut = $driveContentIndexSettings->someWordsMaxHitsAboveCut;
        if ($maxHitsAboveCut <= 0) {
            return;
        }
        $hasBetterHit = false;
        $someWordsHits = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->isBelowCut) {
                continue;
            }
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_SOME_WORDS) {
                $someWordsHits[] = $driveContentSearchHit;
            } elseif ($driveContentSearchHit->rankClass !== null) {
                $hasBetterHit = true;
            }
        }
        if (!$hasBetterHit || count($someWordsHits) <= $maxHitsAboveCut) {
            return;
        }
        usort($someWordsHits, static fn (DriveContentSearchHit $first, DriveContentSearchHit $second): int => $second->score <=> $first->score);
        foreach (array_slice($someWordsHits, $maxHitsAboveCut) as $someWordsHit) {
            $someWordsHit->isBelowCut = true;
        }
    }

    /**
     * The weak-separation guard of meaning: when every hit above the cut was found by meaning only and their
     * similarities, read over every meaning candidate (those below the cut too), do not stand apart
     * ({@see isMeaningSeparationWeak()}), all of them go below the cut. Hits holding only some of the query's words
     * (SOME_WORDS) do not stop the guard: "gewinnspiel preise" found ten logos by meaning and one file holding
     * "preise", none of them certain. A search for
     * a word the index holds only in another language then answers "nothing certain" with the weak hits counted,
     * instead of a list of noise. True when it applied.
     *
     * For a question ({@see isQuestionQuery()}) the noise is read over the candidates found by meaning only: a file
     * holding one of its words ("Aktion": scanned word lists) is pulled towards the question by that word, five such
     * scans made the right answer look like noise. The best similarity is still read over all of them.
     *
     * From 3.15.3 a best similarity at or above `qualityCut.meaningUncertainKeepMinSimilarity` keeps the hits (true is
     * then a signal only): a wider scope must not hide what a narrower one shows as meaningful (all places hid a
     * question's answer at 0.51 that its space showed).
     */
    public static function markUncertainMeaningHitsBelowCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings, bool $isQuestion = false): bool
    {
        $meaningOnlyScores = [];
        // the scores of every meaning candidate, those below the cut too: noise is uniform over all of them, a match
        // stands apart from the rest
        $meaningScores = [];
        $hasHitAboveCut = false;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if (!$driveContentSearchHit->isBelowCut && !in_array($driveContentSearchHit->rankClass, [DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchHit::RANK_CLASS_SOME_WORDS], true)) {
                return false;
            }
            $hasHitAboveCut = $hasHitAboveCut || (!$driveContentSearchHit->isBelowCut && $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING);
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING && $driveContentSearchCandidate->indexHit?->denseScore !== null) {
                $meaningScores[] = (float)$driveContentSearchCandidate->indexHit->denseScore;
                if (!$driveContentSearchCandidate->indexHit->isSparseMatch) {
                    $meaningOnlyScores[] = (float)$driveContentSearchCandidate->indexHit->denseScore;
                }
            }
        }
        if ($isQuestion && $meaningOnlyScores !== [] && $meaningScores !== []) {
            // the best of all, then the meaning-only ones (the best is not counted twice)
            $bestScore = max($meaningScores);
            $meaningScores = max($meaningOnlyScores) < $bestScore ? [$bestScore, ...$meaningOnlyScores] : $meaningOnlyScores;
        }
        if (!$hasHitAboveCut || $meaningScores === [] || !static::isMeaningSeparationWeak($meaningScores, $driveContentIndexSettings->meaningUncertainMinSpread, $driveContentIndexSettings->meaningUncertainBestScoreFloor)) {
            return false;
        }
        if ($driveContentIndexSettings->meaningUncertainKeepMinSimilarity > 0.0 && max($meaningScores) >= $driveContentIndexSettings->meaningUncertainKeepMinSimilarity) {
            return true;
        }
        // the closest MEANING hits above the cut stay as a guess (3.15.5), every other hit goes below it
        $guessHits = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if (!$driveContentSearchHit->isBelowCut && $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
                $guessHits[] = $driveContentSearchHit;
            }
            $driveContentSearchHit->isBelowCut = true;
        }
        usort($guessHits, static fn (DriveContentSearchHit $first, DriveContentSearchHit $second): int => (float)($second->meaningSimilarity ?? 0.0) <=> (float)($first->meaningSimilarity ?? 0.0));
        foreach (array_slice($guessHits, 0, $driveContentIndexSettings->meaningUncertainGuessHits) as $driveContentSearchHit) {
            $driveContentSearchHit->isBelowCut = false;
        }
        return true;
    }

    /**
     * The meaning thresholds by cosine similarity (each 0 = off): a MEANING hit below its meaning floor lies below the
     * cut (`qualityCut.meaningFloorMode`: {@see DriveContentIndexSettings::findMeaningFloorOfHit()}, the text length from
     * {@see DriveIndexPointPayload::findTextCharacters()}); beside a file found by the query's own words (a literal class, not by a part of a word) one below
     * `qualityCut.meaningBesideWordsMinSimilarity`; a one-word query of at most `qualityCut.meaningBesideNamePrefixMaxLetters`
     * letters that names files (EXACT_NAME, NAME_PREFIX: "lernk") keeps none. True when the floor took the last hit
     * above the cut (the answer: `isMeaningUncertain`).
     *
     * @param string[] $queryTokens the query's folded content words
     */
    public static function markMeaningHitsBelowSimilarityFloorsBelowCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings, array $queryTokens): bool
    {
        $hasLiteralWordHit = false;
        $hasNameHit = false;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->isPartialWordMatch || !in_array($driveContentSearchHit->rankClass, DriveContentSearchHit::LITERAL_RANK_CLASSES, true)
                || $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS) {
                continue;
            }
            $hasLiteralWordHit = true;
            $hasNameHit = $hasNameHit || in_array($driveContentSearchHit->rankClass, [DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], true);
        }
        $maxPrefixLetters = $driveContentIndexSettings->meaningBesideNamePrefixMaxLetters;
        $isShortNameQuery = $hasNameHit && $maxPrefixLetters > 0 && count($queryTokens) === 1 && mb_strlen((string)$queryTokens[0]) <= $maxPrefixLetters;
        $bestMeaningSimilarity = 0.0;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
                $bestMeaningSimilarity = max($bestMeaningSimilarity, (float)$driveContentSearchCandidate->hit->meaningSimilarity);
            }
        }
        $isFloorDropped = false;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING || $driveContentSearchHit->isBelowCut) {
                continue;
            }
            $meaningSimilarity = $driveContentSearchHit->meaningSimilarity ?? 0.0;
            $textCharacters = $driveContentSearchCandidate->indexHit?->payload->findTextCharacters($driveContentIndexSettings->chunkCharacters);
            $meaningFloor = $driveContentIndexSettings->findMeaningFloorOfHit($textCharacters, $bestMeaningSimilarity);
            if ($meaningSimilarity < $meaningFloor) {
                $driveContentSearchHit->isBelowCut = true;
                $isFloorDropped = true;
            } elseif ($isShortNameQuery || ($hasLiteralWordHit && $meaningSimilarity < $driveContentIndexSettings->meaningBesideWordsMinSimilarity)) {
                $driveContentSearchHit->isBelowCut = true;
            }
        }
        if (!$isFloorDropped) {
            return false;
        }
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            if (!$driveContentSearchCandidate->hit->isBelowCut) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether meaning scores tell no match from noise: the best is below `$bestScoreFloor`, or the best stands less
     * than `$minRelativeSpread` (a share of the best) above the {@see MEANING_SPREAD_RANK}-th best (the last one when
     * there are fewer; a single hit is judged by the floor alone). Field example: three hits at 0.016 (spread 0), or
     * 43 hits from 0.016 down to 0.010 (the fifth at about 0.0155: spread 0.03) are weak at the default 0.1.
     *
     * @param float[] $meaningScores
     */
    public static function isMeaningSeparationWeak(array $meaningScores, float $minRelativeSpread, float $bestScoreFloor): bool
    {
        if ($meaningScores === []) {
            return false;
        }
        rsort($meaningScores);
        $bestScore = (float)$meaningScores[0];
        if ($bestScore < $bestScoreFloor || $bestScore <= 0.0) {
            return true;
        }
        if (count($meaningScores) < 2) {
            return false;
        }
        $comparedScore = (float)$meaningScores[min(self::MEANING_SPREAD_RANK, count($meaningScores)) - 1];
        return ($bestScore - $comparedScore) / $bestScore < $minRelativeSpread;
    }

    /**
     * The host's translations of a query, cleaned: trimmed, at most {@see MAX_TRANSLATED_TERMS}, each at most
     * {@see MAX_TRANSLATED_TERM_CHARACTERS} characters, without the query itself and without repeats: compared folded
     * and without spaces, hyphens and other separators ("E-Bike-Leasing" is the query "e-bike leasing", no translation)
     *
     * @param string[] $translatedTerms
     * @return string[]
     */
    public static function normalizeTranslatedTerms(array $translatedTerms, string $query): array
    {
        $foldedQuery = static::foldTermWithoutSeparators($query);
        $termsByFoldedTerm = [];
        foreach ($translatedTerms as $translatedTerm) {
            $translatedTerm = trim((string)preg_replace('/\s+/u', ' ', (string)$translatedTerm));
            $foldedTerm = static::foldTermWithoutSeparators($translatedTerm);
            if ($translatedTerm === '' || mb_strlen($translatedTerm) > self::MAX_TRANSLATED_TERM_CHARACTERS || $foldedTerm === $foldedQuery || isset($termsByFoldedTerm[$foldedTerm])) {
                continue;
            }
            $termsByFoldedTerm[$foldedTerm] = $translatedTerm;
            if (count($termsByFoldedTerm) >= self::MAX_TRANSLATED_TERMS) {
                break;
            }
        }
        return array_values($termsByFoldedTerm);
    }

    /**
     * The translated term a node holds in its name or facts (folded); null when none shows there (the index found
     * it in the text)
     *
     * @param string[] $translatedTerms
     */
    public static function findTranslatedTermOfNode(DriveNode $driveNode, array $translatedTerms): ?string
    {
        return static::findTermHeldAsWords((string)$driveNode->name . ' ' . (string)$driveNode->description . ' ' . str_replace(',', ' ', (string)$driveNode->tags), $translatedTerms);
    }

    /**
     * The first term whose words a text holds as whole words (the index's words: {@see DriveSparseTextEncoder::tokenize()},
     * so `ear` is a word of `ear-ring` but not of `feel-fear.png`); null when none does
     *
     * @param string[] $terms
     */
    public static function findTermHeldAsWords(string $text, array $terms): ?string
    {
        $textTokens = array_flip(DriveSparseTextEncoder::tokenize($text));
        foreach ($terms as $term) {
            $termTokens = DriveSparseTextEncoder::tokenize($term);
            if ($termTokens !== [] && array_diff($termTokens, array_keys($textTokens)) === []) {
                return $term;
            }
        }
        return null;
    }

    /**
     * Description-only hits whose machine caption holds the query's words as whole words go back to ALL_WORDS, with
     * their fused score: the caption is a file's words like its text (the facts point indexes it), the description
     * only decided the class because it held the words too (as a word or inside a compound). One query for the
     * captions of those files; without captions nothing changes.
     *
     * @param array<int, int> $descriptionBlobIdsByNodeId blob id by node id of the DESCRIPTION_WORDS hits (method-local map)
     * @param string[] $queryTokens
     * @param array<int, float> $fusedScores fused score by node id (method-local map)
     */
    protected function restoreCaptionWordHits(DriveContentSearchCandidates $driveContentSearchCandidates, array $descriptionBlobIdsByNodeId, array $queryTokens, array $fusedScores): void
    {
        if ($descriptionBlobIdsByNodeId === [] || $queryTokens === []) {
            return;
        }
        try {
            /** @var DriveBlobCaptionsService $driveBlobCaptionsService */
            $driveBlobCaptionsService = DDDService::instance()->getService(DriveBlobCaptionsService::class);
            $driveBlobCaptions = $driveBlobCaptionsService->findCaptionsOfBlobIds(array_values($descriptionBlobIdsByNodeId));
        } catch (Throwable) {
            return;
        }
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveBlobId = $descriptionBlobIdsByNodeId[$driveContentSearchHit->driveNodeId] ?? null;
            if ($driveBlobId === null || $driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS) {
                continue;
            }
            $driveBlobCaption = $driveBlobCaptions->findCaptionOfBlob($driveBlobId);
            if ($driveBlobCaption !== null && static::captionHoldsWholeWords($driveBlobCaption, $queryTokens)) {
                $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_ALL_WORDS;
                $driveContentSearchHit->isPartialWordMatch = false;
                $driveContentSearchHit->score = $fusedScores[$driveContentSearchHit->driveNodeId] ?? $driveContentSearchHit->score;
            }
        }
    }

    /**
     * Whether a machine caption (its text, visible text and keywords) holds every query token as a whole word
     *
     * @param string[] $queryTokens
     */
    public static function captionHoldsWholeWords(DriveBlobCaption $driveBlobCaption, array $queryTokens): bool
    {
        return $queryTokens !== [] && static::holdsWholeWords(DriveNode::foldName($driveBlobCaption->buildFactsText()), $queryTokens);
    }

    /**
     * Meaning hits beside word hits: when the search found a file by its words (a literal class, a translation or the
     * description, not by a compound alone), a MEANING hit stays above the cut only when its similarity is at least
     * `qualityCut.meaningBesideWordsMinShare` of the best similarity of a file found by words (a picture as close as
     * the matching one). When no word hit has a similarity, the meaning hits stay only when they stand apart from the
     * other meaning candidates ({@see isMeaningSeparationWeak()}). Field: "auge" gave the eye picture by translation
     * and anger, ear, knee by meaning; "wut" one word hit and 16 meaning hits. 0 switches it off.
     */
    public static function markMeaningHitsBesideWordHitsBelowCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $minShare = $driveContentIndexSettings->meaningBesideWordsMinShare;
        if ($minShare <= 0.0) {
            return;
        }
        $wordRankClasses = [...DriveContentSearchHit::LITERAL_RANK_CLASSES, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS];
        $hasWordHit = false;
        $bestWordHitMeaningScore = null;
        $meaningScores = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $indexHit = $driveContentSearchCandidate->indexHit;
            if (in_array($driveContentSearchHit->rankClass, $wordRankClasses, true) && !$driveContentSearchHit->isPartialWordMatch) {
                $hasWordHit = true;
                if ($indexHit !== null && $indexHit->isDenseMatch) {
                    $bestWordHitMeaningScore = max($bestWordHitMeaningScore ?? 0.0, (float)$indexHit->denseScore);
                }
            } elseif ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING && $indexHit !== null && $indexHit->isDenseMatch) {
                $meaningScores[] = (float)$indexHit->denseScore;
            }
        }
        if (!$hasWordHit || $meaningScores === []) {
            return;
        }
        $isWeak = $bestWordHitMeaningScore === null
            && static::isMeaningSeparationWeak($meaningScores, $driveContentIndexSettings->meaningUncertainMinSpread, $driveContentIndexSettings->meaningUncertainBestScoreFloor);
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING || $driveContentSearchHit->isBelowCut) {
                continue;
            }
            $denseScore = (float)($driveContentSearchCandidate->indexHit?->denseScore ?? 0.0);
            if ($bestWordHitMeaningScore !== null ? $denseScore < $bestWordHitMeaningScore * $minShare : $isWeak) {
                $driveContentSearchHit->isBelowCut = true;
            }
        }
    }

    /** `settings.search.passageHitsPerPage` when not set */
    public const int DEFAULT_PASSAGE_HITS_PER_PAGE = 20;

    /**
     * How many hits of a page get their passage (the stored text of each is read to cut it, up to `search.passageTextMaxBytes`):
     * `settings.search.passageHitsPerPage` (0 = every hit of the page). Field: 50 passages of "hand" took 800 to 1130 ms.
     */
    public static function findPassageHitsPerPage(): int
    {
        return max(0, (int)(static::readSearchSetting('passageHitsPerPage') ?? self::DEFAULT_PASSAGE_HITS_PER_PAGE));
    }

    /** `settings.search.enrichmentBudgetMilliseconds` when not set */
    public const int DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS = 1500;

    /**
     * Whether a search that took `$elapsedMilliseconds` so far skips what only adds to its page (further matches, the
     * matched sentence, place counts, facets): `settings.search.enrichmentBudgetMilliseconds` (0 = never)
     */
    public static function isEnrichmentBudgetSpent(int $elapsedMilliseconds): bool
    {
        $budgetMilliseconds = (int)(static::readSearchSetting('enrichmentBudgetMilliseconds') ?? self::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS);
        return $budgetMilliseconds > 0 && $elapsedMilliseconds >= $budgetMilliseconds;
    }

    /** A setting of `settings.search` (null when not set or not readable) */
    public static function readSearchSetting(string $name): mixed
    {
        try {
            return DriveServerSettings::get('settings.search.' . $name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The rank class of a candidate (best first: {@see DriveContentSearchHit::RANK_CLASSES}); null when it is no hit.
     * Name hits (the name holds every word of the query): EXACT_NAME when the folded name (or the name without its
     * extension) is the query, NAME_PREFIX when it starts with it, PHRASE when it holds the query of two words or more
     * as one phrase, else ALL_WORDS. Index hits: PHRASE when the file's description or tags hold that phrase, ALL_WORDS
     * when its words cover every content word, MEANING when the meaning found it, else SOME_WORDS.
     */
    public static function findRankClass(DriveNode $driveNode, bool $isNameHit, ?DriveIndexHit $driveIndexHit, string $foldedQuery, int $queryTokenCount, float $wordCoverage): ?string
    {
        $isMultiWordQuery = str_contains($foldedQuery, ' ');
        if ($isNameHit) {
            $foldedName = DriveNode::foldName((string)$driveNode->name);
            $foldedBaseName = DriveNode::foldName((string)preg_replace('/\.[^.\s]{1,16}$/u', '', (string)$driveNode->name));
            if ($foldedName === $foldedQuery || $foldedBaseName === $foldedQuery) {
                return DriveContentSearchHit::RANK_CLASS_EXACT_NAME;
            }
            if (str_starts_with($foldedName, $foldedQuery)) {
                return DriveContentSearchHit::RANK_CLASS_NAME_PREFIX;
            }
            if ($isMultiWordQuery && str_contains($foldedName, $foldedQuery)) {
                return DriveContentSearchHit::RANK_CLASS_PHRASE;
            }
            return DriveContentSearchHit::RANK_CLASS_ALL_WORDS;
        }
        if ($driveIndexHit === null) {
            return null;
        }
        if ($isMultiWordQuery && $driveIndexHit->isSparseMatch) {
            $foldedFacts = DriveNode::foldName((string)$driveNode->description . ' ' . str_replace(',', ' ', (string)$driveNode->tags));
            if (str_contains((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $foldedFacts), (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $foldedQuery))) {
                return DriveContentSearchHit::RANK_CLASS_PHRASE;
            }
        }
        if ($driveIndexHit->isSparseMatch && $wordCoverage >= 1.0) {
            return DriveContentSearchHit::RANK_CLASS_ALL_WORDS;
        }
        if ($driveIndexHit->isDenseMatch) {
            return DriveContentSearchHit::RANK_CLASS_MEANING;
        }
        return $driveIndexHit->isSparseMatch ? DriveContentSearchHit::RANK_CLASS_SOME_WORDS : null;
    }

    /**
     * The share of the query's content words a hit holds: from the word counts of the index for a query of several
     * words; for one word, 1 when the words part found the hit, else 0
     */
    public static function findWordCoverage(?DriveIndexHit $driveIndexHit, int $queryTokenCount, ?int $termCount): float
    {
        if ($driveIndexHit === null || !$driveIndexHit->isSparseMatch) {
            return 0.0;
        }
        if ($queryTokenCount <= 1) {
            return 1.0;
        }
        // a sparse match the word counts did not see (beyond their candidates) holds at least one word
        return min(1.0, max(1, (int)$termCount) / $queryTokenCount);
    }

    /**
     * The quality cut, marked on the candidates (`isBelowCut`): name hits and ALL_WORDS / PHRASE hits always pass; a
     * MEANING hit needs `meaningMinScore` and at most `meaningRelativeMargin` below the best meaning (similarity) of the
     * MEANING hits and the hits holding every word (name, PHRASE, ALL_WORDS; from 3.15.3 not of SOME_WORDS, translation
     * or description hits: a scanned word list holding one word of the query at 0.50 put the right file at 0.45 below
     * the cut, {@see MEANING_RELATIVE_REFERENCE_RANK_CLASSES}); a SOME_WORDS
     * hit needs `minWordCoverage` and at most `maxWordCoverageGap` below the best word coverage of the search.
     *
     * @param DriveContentSearchCandidates $driveContentSearchCandidates the candidates of one search
     */
    /** The classes whose similarity sets the bar of the MEANING hits' relative margin ({@see markHitsBelowQualityCut()}) */
    public const array MEANING_RELATIVE_REFERENCE_RANK_CLASSES = [
        DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX,
        DriveContentSearchHit::RANK_CLASS_PHRASE, DriveContentSearchHit::RANK_CLASS_ALL_WORDS,
    ];

    public static function markHitsBelowQualityCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $bestMeaningScore = 0.0;
        $bestWordCoverage = 0.0;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $bestWordCoverage = max($bestWordCoverage, $driveContentSearchCandidate->wordCoverage);
            // the best meaning of the meaning hits and of the files holding every word: a weak meaning hit is weak beside
            // them, not beside a file holding one of the words (a scanned word list) or a translation
            if ($driveContentSearchCandidate->indexHit !== null && $driveContentSearchCandidate->indexHit->isDenseMatch
                && in_array($driveContentSearchCandidate->hit->rankClass, self::MEANING_RELATIVE_REFERENCE_RANK_CLASSES, true) && !$driveContentSearchCandidate->hit->isPartialWordMatch) {
                $bestMeaningScore = max($bestMeaningScore, (float)$driveContentSearchCandidate->indexHit->denseScore);
            }
        }
        $hasLiteralHit = false;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $hasLiteralHit = $hasLiteralHit || in_array($driveContentSearchCandidate->hit->rankClass, DriveContentSearchHit::LITERAL_RANK_CLASSES, true);
        }
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS) {
                // a description-only hit stays only when nothing matched by name or text, and never by a compound alone
                $driveContentSearchHit->isBelowCut = $hasLiteralHit || $driveContentSearchHit->isPartialWordMatch;
            } elseif ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
                $denseScore = $driveContentSearchCandidate->indexHit?->denseScore ?? 0.0;
                $driveContentSearchHit->isBelowCut = $denseScore < $driveContentIndexSettings->meaningMinScore
                    || $denseScore < $bestMeaningScore - $driveContentIndexSettings->meaningRelativeMargin;
            } elseif ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_SOME_WORDS) {
                $driveContentSearchHit->isBelowCut = $driveContentSearchCandidate->wordCoverage < max($driveContentIndexSettings->minWordCoverage, $bestWordCoverage - $driveContentIndexSettings->maxWordCoverageGap);
            }
        }
    }

    /** Milliseconds since a `hrtime(true)` start */
    public static function findElapsedMilliseconds(int|float $startedAtNanoseconds): int
    {
        return (int)round((hrtime(true) - $startedAtNanoseconds) / 1_000_000);
    }

    /**
     * The phases of a slow search in the log (`[CloudDrive] content search … ms: names=… embed=… index=… accept=…
     * passages=… total=…`): a warning past {@see SLOW_SEARCH_MILLISECONDS}, else nothing
     */
    protected function logPhaseTimings(DriveContentSearchPage $driveContentSearchPage, int $totalMilliseconds, int $candidateCount): void
    {
        if ($totalMilliseconds < self::SLOW_SEARCH_MILLISECONDS) {
            return;
        }
        DDDService::instance()->getLogger()->warning(sprintf(
            '[CloudDrive] content search took %d ms: %s; candidates=%d belowCut=%d meaningSkipped=%s',
            $totalMilliseconds,
            $driveContentSearchPage->phaseTimings,
            $candidateCount,
            $driveContentSearchPage->belowCutCount,
            $driveContentSearchPage->meaningSkipped ? 'yes' : 'no'
        ));
    }

    /**
     * Reciprocal rank fusion of the index's and the names' ranking, weighted; node id => fused score, best first.
     *
     * @param int[] $contentRankedNodeIds
     * @param int[] $nameRankedNodeIds
     * @return array<int, float> fused scores by node id (method-local map)
     */
    public static function fuseRanks(array $contentRankedNodeIds, array $nameRankedNodeIds, float $contentWeight, float $nameWeight): array
    {
        $fusedScores = [];
        foreach ([[$contentRankedNodeIds, $contentWeight], [$nameRankedNodeIds, $nameWeight]] as [$rankedNodeIds, $weight]) {
            foreach (array_values($rankedNodeIds) as $rank => $driveNodeId) {
                $fusedScores[(int)$driveNodeId] = ($fusedScores[(int)$driveNodeId] ?? 0.0) + $weight / (self::FUSION_RANK_CONSTANT + $rank + 1);
            }
        }
        arsort($fusedScores);
        return $fusedScores;
    }

    /**
     * Whether a hit was found only by the meaning of a file's facts point (name, path, description, tags): no word,
     * no passage. Such a hit needs `factsMeaningScoreFloor` and is ranked after the others.
     */
    public static function isFactsMeaningOnlyHit(?DriveIndexHit $driveIndexHit): bool
    {
        return $driveIndexHit !== null && $driveIndexHit->isDenseMatch && !$driveIndexHit->isSparseMatch
            && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_FACTS;
    }

    /** Extensions of markup text files: a literal hit only in their passages ranks like one in code ({@see isCodeOrMarkupPassageHit()}) */
    public const array MARKUP_TEXT_EXTENSIONS = ['md', 'markdown', 'mdx', 'rst', 'adoc', 'asciidoc', 'tex', 'textile'];

    /** Content types of markup text files (beside {@see MARKUP_TEXT_EXTENSIONS}) */
    public const array MARKUP_TEXT_CONTENT_TYPES = ['text/markdown', 'text/x-markdown', 'text/x-rst', 'text/asciidoc', 'text/x-tex'];

    /**
     * The place of a candidate's rank class in the order ({@see DriveContentSearchHit::RANK_CLASSES}): an ALL_WORDS hit
     * found only in a passage of a code or markup file sits right after TRANSLATED_WORDS (a translation in a name,
     * caption or description is the better answer than a page source); every other hit at its class
     */
    public static function findRankClassOrder(DriveContentSearchCandidate $driveContentSearchCandidate): float
    {
        $rankClassOrder = (float)array_search($driveContentSearchCandidate->hit->rankClass, DriveContentSearchHit::RANK_CLASSES, true);
        if ($driveContentSearchCandidate->hit->rankClass === DriveContentSearchHit::RANK_CLASS_ALL_WORDS && static::isCodeOrMarkupPassageHit($driveContentSearchCandidate)) {
            return (float)array_search(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, DriveContentSearchHit::RANK_CLASSES, true) + 0.5;
        }
        return $rankClassOrder;
    }

    /** Whether a candidate was found in a passage of a code file ({@see DriveFileFamily::FAMILY_CODE}) or a markup text file */
    public static function isCodeOrMarkupPassageHit(DriveContentSearchCandidate $driveContentSearchCandidate): bool
    {
        $payload = $driveContentSearchCandidate->indexHit?->payload;
        if ($driveContentSearchCandidate->hit->matchedPart !== DriveContentSearchHit::MATCHED_PART_PASSAGE || $payload === null) {
            return false;
        }
        if ($payload->family === DriveFileFamily::FAMILY_CODE) {
            return true;
        }
        $contentType = strtolower(trim(explode(';', (string)$payload->contentType)[0]));
        return in_array(strtolower(ltrim((string)$payload->extension, '.')), static::MARKUP_TEXT_EXTENSIONS, true) || in_array($contentType, static::MARKUP_TEXT_CONTENT_TYPES, true);
    }

    /**
     * The order of a run's candidates: above the cut first, then by rank class, then by where it matched
     * ({@see findMatchedPartOrder()}), then inside the class: DESCRIPTION_WORDS by the length-normalised score, MEANING
     * by `meaningSimilarity` (the similarity the answer shows; 3.15.2, before only for a question: the fused order put a
     * file at 0.43 at rank 37 behind files at 0.34; code passages too from 3.15.3), every other class by the fused order (`$fusedPositions`: node id
     * => position). Inside a class a file found by its name, caption or description comes before one found in a passage
     * and a passage of a code or markup file comes last ("fuß": the picture of a foot before a style sheet holding it);
     * a file holding all the words only in a passage of code or markup ranks after the translation hits.
     *
     * @param array<int, int> $fusedPositions
     */
    public static function sortRankedCandidates(DriveContentSearchCandidates $driveContentSearchCandidates, array $fusedPositions): void
    {
        $orderInClass = static fn (DriveContentSearchHit $driveContentSearchHit): float => match ($driveContentSearchHit->rankClass) {
            DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS => -$driveContentSearchHit->score,
            DriveContentSearchHit::RANK_CLASS_MEANING => -(float)($driveContentSearchHit->meaningSimilarity ?? 0.0),
            default => (float)($fusedPositions[$driveContentSearchHit->driveNodeId] ?? PHP_INT_MAX),
        };
        $driveContentSearchCandidates->sort(static fn (DriveContentSearchCandidate $first, DriveContentSearchCandidate $second): int => [$first->hit->isBelowCut, static::findRankClassOrder($first), static::findMatchedPartOrder($first), $orderInClass($first->hit)]
            <=> [$second->hit->isBelowCut, static::findRankClassOrder($second), static::findMatchedPartOrder($second), $orderInClass($second->hit)]);
    }

    /**
     * The order of a candidate inside its rank class by where it matched: 0 its facts (name, caption, description,
     * tags), 1 a passage, 2 a passage of a code or markup file ({@see DriveFileFamily::FAMILY_CODE}); a MEANING hit 1
     * wherever it matched (code too, 3.15.3); a candidate without an index hit (found by its name only) counts as facts
     */
    public static function findMatchedPartOrder(DriveContentSearchCandidate $driveContentSearchCandidate): int
    {
        // found by meaning, the similarity alone orders (3.15.2; code too from 3.15.3: a style file at 0.47 stood behind a
        // PDF at 0.43): a picture's caption is no better than a passage, code no worse
        if ($driveContentSearchCandidate->hit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
            return 1;
        }
        if ($driveContentSearchCandidate->hit->matchedPart !== DriveContentSearchHit::MATCHED_PART_PASSAGE) {
            return 0;
        }
        return static::isCodeOrMarkupPassageHit($driveContentSearchCandidate) ? 2 : 1;
    }

    /**
     * Whether a query is a question, not keywords: at least {@see QUESTION_MIN_WORDS} words, more function words than
     * content words ("Was gibt es bei der Aktion im Frühling zu gewinnen?": ten words, three content words; "Brot backen
     * in der Nacht" and "Bild von einem wütenden Kind" are keywords with their articles)
     */
    public static function isQuestionQuery(string $query): bool
    {
        $wordCount = count(preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($wordCount < self::QUESTION_MIN_WORDS) {
            return false;
        }
        $contentWordCount = count(DriveSparseTextEncoder::findQueryContentTokens($query));
        return $wordCount - $contentWordCount > $contentWordCount;
    }

    /** PASSAGE (a passage of the text) or DESCRIPTION (the facts: name, path, description, tags); null for a name hit */
    public static function findMatchedPart(?DriveIndexHit $driveIndexHit): ?string
    {
        if ($driveIndexHit === null) {
            return null;
        }
        return $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_CONTENT ? DriveContentSearchHit::MATCHED_PART_PASSAGE : DriveContentSearchHit::MATCHED_PART_DESCRIPTION;
    }

    /**
     * MEANING, WORDS or NAME: WORDS only when the words part found the hit (the query's content words, never a function
     * word: {@see DriveSparseTextEncoder::encodeQuery()}; the reader sees them), MEANING for a hit only the vectors
     * found, else the name.
     */
    public static function findMatchedBy(?DriveIndexHit $driveIndexHit): string
    {
        if ($driveIndexHit === null) {
            return DriveContentSearchHit::MATCHED_BY_NAME;
        }
        if ($driveIndexHit->isSparseMatch) {
            return DriveContentSearchHit::MATCHED_BY_WORDS;
        }
        return $driveIndexHit->isDenseMatch ? DriveContentSearchHit::MATCHED_BY_MEANING : DriveContentSearchHit::MATCHED_BY_NAME;
    }

    /**
     * The nodes whose name holds the query's words, best first (PostgreSQL's name search with the request's filters).
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @return int[]
     */
    protected function findNameRankedNodeIds(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, int $candidateLimit): array
    {
        $nameListQuery = clone $driveNodeListQuery;
        $nameListQuery->nameQuery = $query;
        $nameListQuery->offset = 0;
        $nameListQuery->limit = min($candidateLimit, DriveNodesService::MAX_LIST_LIMIT);
        $nameRankedNodeIds = [];
        foreach ($this->getDriveNodesService()->findNodesOfSpacesByListQuery($driveSpaceIds, $nameListQuery, $includeSystemOfSpaceIds)->getElements() as $driveNode) {
            $nameRankedNodeIds[] = (int)$driveNode->id;
        }
        return $nameRankedNodeIds;
    }

    /**
     * The candidates PostgreSQL accepts, by id: in the searched spaces, not trashed, system nodes only where shown,
     * matching the request's filters (the folder's subtree included)
     *
     * @param int[] $candidateNodeIds
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @return array<int, DriveNode> accepted nodes by id (method-local map)
     */
    protected function findAcceptedNodesById(array $candidateNodeIds, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds): array
    {
        $acceptedNodesById = [];
        foreach (array_chunk($candidateNodeIds, DriveNodeListQuery::MAX_NODE_IDS) as $candidateNodeIdBatch) {
            $acceptListQuery = clone $driveNodeListQuery;
            $acceptListQuery->nameQuery = null;
            $acceptListQuery->driveNodeIds = $candidateNodeIdBatch;
            $acceptListQuery->offset = 0;
            $acceptListQuery->limit = count($candidateNodeIdBatch);
            foreach ($this->getDriveNodesService()->findNodesOfSpacesByListQuery($driveSpaceIds, $acceptListQuery, $includeSystemOfSpaceIds)->getElements() as $driveNode) {
                $acceptedNodesById[(int)$driveNode->id] = $driveNode;
            }
        }
        return $acceptedNodesById;
    }

    /**
     * The released blob of each node's current version (id and storage key only).
     *
     * @param int[] $driveNodeIds
     * @return array<int, DriveBlob> by node id (method-local map)
     */
    protected function findCurrentBlobsOfNodes(array $driveNodeIds): array
    {
        if ($driveNodeIds === []) {
            return [];
        }
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "node"."id" AS "driveNodeId", "blob"."id" AS "driveBlobId", "blob"."storageKey", "blob"."contentType" FROM "' . DBDriveNodeModel::getTableName() . '" AS "node" '
            . 'JOIN "' . DBDriveFileVersionModel::getTableName() . '" AS "version" ON "version"."id" = "node"."currentVersionId" '
            . 'JOIN "' . DBDriveBlobModel::getTableName() . '" AS "blob" ON "blob"."id" = "version"."driveBlobId" '
            . 'WHERE "node"."id" = ANY(CAST(? AS bigint[])) AND "blob"."state" = ?',
            ['{' . implode(',', array_map('intval', $driveNodeIds)) . '}', DriveBlob::STATE_RELEASED]
        );
        $blobsByNodeId = [];
        foreach ($rows as $row) {
            $driveBlob = new DriveBlob();
            $driveBlob->id = (int)$row['driveBlobId'];
            $driveBlob->storageKey = (string)$row['storageKey'];
            $driveBlob->contentType = $row['contentType'] !== null ? (string)$row['contentType'] : null;
            $blobsByNodeId[(int)$row['driveNodeId']] = $driveBlob;
        }
        return $blobsByNodeId;
    }

    /**
     * The caption matches of a page's hits found by their facts ({@see addCaptionMatch()})
     */
    protected function addCaptionMatchesOfPage(DriveContentSearchCandidates $pageCandidates, string $query): void
    {
        $driveBlobCaptions = $this->findCaptionsOfFactsHits($pageCandidates);
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            if ($driveIndexHit instanceof DriveIndexHit && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_FACTS && $driveIndexHit->payload->driveBlobId !== null) {
                static::addCaptionMatch($driveContentSearchCandidate->hit, $driveBlobCaptions->findCaptionOfBlob((int)$driveIndexHit->payload->driveBlobId), $query);
            }
        }
    }

    /**
     * The captions of the files among a page's hits found by their facts (one query)
     */
    protected function findCaptionsOfFactsHits(DriveContentSearchCandidates $pageCandidates): DriveBlobCaptions
    {
        $driveBlobIds = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            // every facts hit with a blob (the engine's payload carries no type; only pictures have captions)
            if ($driveIndexHit instanceof DriveIndexHit && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_FACTS && $driveIndexHit->payload->driveBlobId !== null) {
                $driveBlobIds[] = (int)$driveIndexHit->payload->driveBlobId;
            }
        }
        if ($driveBlobIds === []) {
            return new DriveBlobCaptions();
        }
        try {
            /** @var DriveBlobCaptionsService $driveBlobCaptionsService */
            $driveBlobCaptionsService = DDDService::instance()->getService(DriveBlobCaptionsService::class);
            return $driveBlobCaptionsService->findCaptionsOfBlobIds($driveBlobIds);
        } catch (Throwable) {
            return new DriveBlobCaptions();
        }
    }

    /**
     * A facts hit of a captioned picture: the caption's part the query matched ({@see DriveBlobCaption::findMatchText()})
     * as `meaningMatchText`, and the caption as the passage (the match line shows the description first, when there is one)
     */
    public static function addCaptionMatch(DriveContentSearchHit $driveContentSearchHit, ?DriveBlobCaption $driveBlobCaption, string $query): void
    {
        if ($driveBlobCaption === null) {
            return;
        }
        $driveContentSearchHit->meaningMatchText = $driveBlobCaption->findMatchText($query);
        $driveContentSearchHit->captionText = $driveBlobCaption->text !== '' ? mb_substr($driveBlobCaption->text, 0, self::PASSAGE_CHARACTERS) : null;
    }

    /**
     * Files in the search's scope whose content the index cannot read yet: pictures without description, tags or
     * machine caption, and PDFs without text that OCR did not read (marked by the text job, {@see DriveDocumentTextService::recordTextStateOfBlob()};
     * a PDF stored before that mark counts once the backfill or a new version read it). Live files of the given spaces
     * (system files only in `$includeSystemOfSpaceIds`), below the list query's folder when it names one. Null without the
     * derivatives table or on a failure (the field stays unknown).
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     */
    public function countUnreadableFiles(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds = []): ?int
    {
        return $this->countUnreadableFilesByKind($driveSpaceIds, $driveNodeListQuery, $includeSystemOfSpaceIds)?->getTotalCount();
    }

    /**
     * {@see countUnreadableFiles()} split into scanned PDFs and pictures without description: two counts on the
     * conditions of the list filter `unreadable` ({@see DriveNodesService::applyUnreadableFilter()}), so a count and
     * its list agree. Null without the derivatives table or on a failure.
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     */
    public function countUnreadableFilesByKind(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds = []): ?DriveUnreadableFileCounts
    {
        $driveSpaceIds = array_values(array_unique(array_map('intval', $driveSpaceIds)));
        if ($driveSpaceIds === []) {
            return DriveUnreadableFileCounts::create(0, 0);
        }
        try {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            if (!$driveBlobDerivativesService->isDerivativesTablePresent()) {
                return null;
            }
            $countsByKind = [];
            foreach (DriveNodeListQuery::UNREADABLE_KINDS as $unreadableKind) {
                $unreadableListQuery = new DriveNodeListQuery();
                $unreadableListQuery->isRecursive = true;
                $unreadableListQuery->belowFolderNodeId = count($driveSpaceIds) === 1 ? $driveNodeListQuery->belowFolderNodeId : null;
                $unreadableListQuery->unreadableKinds = [$unreadableKind];
                $countsByKind[$unreadableKind] = $this->getDriveNodesService()->countNodesOfSpacesByListQuery($driveSpaceIds, $unreadableListQuery, $includeSystemOfSpaceIds);
            }
            return DriveUnreadableFileCounts::create($countsByKind[DriveNodeListQuery::UNREADABLE_SCANNED_PDF], $countsByKind[DriveNodeListQuery::UNREADABLE_PICTURE_WITHOUT_DESCRIPTION]);
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] count of unreadable files failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
    }

    /**
     * The passages of a page's content hits. A hit whose index point names its passage's window in the stored text
     * (3.20.0, {@see DriveIndexPointPayload::hasPassageWindow()}) reads only those bytes (one small ranged GET each,
     * {@see DriveDocumentTextService::readPassageWindowsWithinDeadline()}); a hit of an older point reads the start of
     * its stored text as before ({@see DriveDocumentTextService::findTextsOfBlobsWithinDeadline()}, up to
     * `search.passageTextMaxBytes`), a passage only when the stored text is the one the point was made from. Both
     * within the passages' time; a hit whose read did not end in time keeps its place without a passage (BUDGET). Page,
     * its kind (PAGE, SLIDE, SHEET) and the line where known. Answers the whole texts read (the further matches use them).
     *
     * Field (3.19.0, an S3-compatible store): every page of the drive's search missed the 1000 ms budget, because up to
     * twenty reads of 512 KiB each (10 MiB a page) do not fit into a second of a dev deployment's bandwidth; a window
     * is about 1 to 4 KiB.
     *
     * @param DriveContentSearchCandidates $pageCandidates the page's hits
     * @param array<int, DriveBlob> $currentBlobsByNodeId
     */
    protected function addPassagesOfPage(DriveContentSearchCandidates $pageCandidates, array $currentBlobsByNodeId): ?DriveBlobDocumentTexts
    {
        $blobsByNodeId = static::findBlobsOfPassageHits($pageCandidates, $currentBlobsByNodeId);
        if ($blobsByNodeId === []) {
            return null;
        }
        $passagesDeadlineAtNanoseconds = $this->findPassagesDeadlineAtNanoseconds();
        if (hrtime(true) >= $passagesDeadlineAtNanoseconds) {
            static::markPassagesOmitted($pageCandidates, $currentBlobsByNodeId, DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET);
            return null;
        }
        $driveTextPassageWindowReads = new DriveTextPassageWindowReads();
        $wholeTextBlobsByNodeId = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveNodeId = $driveContentSearchCandidate->hit->driveNodeId;
            $driveBlob = $blobsByNodeId[$driveNodeId] ?? null;
            if ($driveBlob === null) {
                continue;
            }
            $driveTextPassageWindow = $driveContentSearchCandidate->indexHit->payload->findPassageWindow();
            if ($driveTextPassageWindow !== null && (string)$driveBlob->storageKey !== '') {
                $driveTextPassageWindowRead = DriveTextPassageWindowRead::create($driveNodeId, (int)$driveBlob->id, (string)$driveBlob->storageKey, $driveTextPassageWindow);
                $driveTextPassageWindowReads->add($driveTextPassageWindowRead);
            } else {
                $wholeTextBlobsByNodeId[$driveNodeId] = $driveBlob;
            }
        }
        // the texts the further matches will cut from, read in the same round (3.20.1): they add nothing past their own
        // budget, and the round ends with the slowest window when they are faster
        $furtherMatchTextBlobs = $this->findBlobsForFurtherMatchesOfPage($pageCandidates, $blobsByNodeId, $wholeTextBlobsByNodeId);
        $driveBlobDocumentTexts = $this->getDriveDocumentTextService()->readPassagesOfPageWithinDeadlines(
            $driveTextPassageWindowReads,
            array_values($wholeTextBlobsByNodeId),
            $furtherMatchTextBlobs,
            $passagesDeadlineAtNanoseconds,
            hrtime(true) + static::findFurtherMatchesBudgetMilliseconds() * 1_000_000,
            static::findPassageTextMaxBytes()
        );
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            $driveTextPassageWindowRead = $driveTextPassageWindowReads->findReadOfNode($driveContentSearchHit->driveNodeId);
            if ($driveTextPassageWindowRead !== null) {
                static::addPassageFromWindowRead($driveContentSearchHit, $driveIndexHit, $driveTextPassageWindowRead);
                continue;
            }
            $driveBlob = $wholeTextBlobsByNodeId[$driveContentSearchHit->driveNodeId] ?? null;
            if ($driveBlob !== null && $driveBlobDocumentTexts->isTextOfBlobNotReadInTime((int)$driveBlob->id)) {
                $driveContentSearchHit->passageOmittedReason = DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET;
                continue;
            }
            $driveDocumentText = $driveBlob !== null ? $driveBlobDocumentTexts->findTextOfBlob((int)$driveBlob->id) : null;
            if (!$driveDocumentText instanceof DriveDocumentText || !$driveDocumentText->isReady() || $driveDocumentText->textSha256 !== $driveIndexHit->payload->textSha256) {
                continue;
            }
            if (!$driveDocumentText->holdsTextRange((int)$driveIndexHit->payload->textStart, (int)$driveIndexHit->payload->textLength)) {
                $driveContentSearchHit->passageOmittedReason = DriveContentSearchHit::PASSAGE_OMITTED_REASON_READ_CAP;
                continue;
            }
            $passage = $driveDocumentText->findPassage((int)$driveIndexHit->payload->textStart, (int)$driveIndexHit->payload->textLength, self::PASSAGE_CHARACTERS);
            $driveContentSearchHit->passage = $passage !== '' ? $passage : null;
            $driveContentSearchHit->passagePointId = $driveContentSearchHit->passage !== null ? $driveIndexHit->pointId : null;
            // a page only where the document has pages (a text file is one page)
            $hasPages = count($driveDocumentText->pageTexts) > 1;
            $driveContentSearchHit->page = $hasPages ? $driveIndexHit->payload->page : null;
            $driveContentSearchHit->pageKind = $driveContentSearchHit->page !== null ? static::findPageKind($driveIndexHit->payload->family) : null;
            $driveContentSearchHit->line = !$hasPages ? $driveDocumentText->findLineOfOffset((int)$driveIndexHit->payload->textStart) : null;
            $driveContentSearchHit->isReadByOcr = $driveDocumentText->isPageReadByOcr($driveIndexHit->payload->page);
        }
        return $driveBlobDocumentTexts;
    }

    /**
     * The blobs of the page's word hits that read their passage from a window and whose further matches need the
     * stored text (`search.furtherMatchesPerHit` and `search.furtherMatchesBudgetMilliseconds` on, the request's
     * deadline not spent): read in the passages' round ({@see addPassagesOfPage()})
     *
     * @param array<int, DriveBlob> $blobsByNodeId
     * @param array<int, DriveBlob> $wholeTextBlobsByNodeId the blobs whose text the passages read anyway
     * @return DriveBlob[]
     */
    protected function findBlobsForFurtherMatchesOfPage(DriveContentSearchCandidates $pageCandidates, array $blobsByNodeId, array $wholeTextBlobsByNodeId): array
    {
        if ((int)(static::readSearchSetting('furtherMatchesPerHit') ?? 3) < 1 || static::findFurtherMatchesBudgetMilliseconds() < 1 || $this->isSearchDeadlineSpent()) {
            return [];
        }
        $furtherMatchTextBlobs = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveNodeId = $driveContentSearchCandidate->hit->driveNodeId;
            $driveBlob = $blobsByNodeId[$driveNodeId] ?? null;
            if ($driveBlob === null || isset($wholeTextBlobsByNodeId[$driveNodeId]) || !$driveContentSearchCandidate->indexHit->isSparseMatch) {
                continue;
            }
            $furtherMatchTextBlobs[(int)$driveBlob->id] = $driveBlob;
        }
        return array_values($furtherMatchTextBlobs);
    }

    /**
     * The passage of a hit from its window's read: BUDGET when the read did not end in time, none when the window's
     * bytes are no longer the stored text's (written again since: the index catches up), else the same passage, page,
     * line and OCR mark as from the whole text
     */
    public static function addPassageFromWindowRead(DriveContentSearchHit $driveContentSearchHit, DriveIndexHit $driveIndexHit, DriveTextPassageWindowRead $driveTextPassageWindowRead): void
    {
        if (!$driveTextPassageWindowRead->isReadInTime) {
            $driveContentSearchHit->passageOmittedReason = DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET;
            return;
        }
        if ($driveTextPassageWindowRead->windowText === null) {
            return;
        }
        $payload = $driveIndexHit->payload;
        $passage = DriveDocumentText::findPassageInWindow($driveTextPassageWindowRead->windowText, $driveTextPassageWindowRead->passageWindow->textStart, (int)$payload->textStart, (int)$payload->textLength, self::PASSAGE_CHARACTERS);
        if ($passage === '') {
            return;
        }
        $driveContentSearchHit->passage = $passage;
        $driveContentSearchHit->passagePointId = $driveIndexHit->pointId;
        // a text of one page carries the line of its passage, a text of several pages its page
        $hasPages = $payload->passageLine === null;
        $driveContentSearchHit->page = $hasPages ? $payload->page : null;
        $driveContentSearchHit->pageKind = $driveContentSearchHit->page !== null ? static::findPageKind($payload->family) : null;
        $driveContentSearchHit->line = $payload->passageLine;
        $driveContentSearchHit->isReadByOcr = $payload->isPassageReadByOcr;
    }

    /**
     * The current blobs of the hits found in a passage of their text (CONTENT points) by node id
     *
     * @param array<int, DriveBlob> $currentBlobsByNodeId
     * @return array<int, DriveBlob> method-local map
     */
    public static function findBlobsOfPassageHits(DriveContentSearchCandidates $driveContentSearchCandidates, array $currentBlobsByNodeId): array
    {
        $blobsByNodeId = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            if ($driveIndexHit instanceof DriveIndexHit && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_CONTENT
                && isset($currentBlobsByNodeId[$driveContentSearchHit->driveNodeId])) {
                $blobsByNodeId[$driveContentSearchHit->driveNodeId] = $currentBlobsByNodeId[$driveContentSearchHit->driveNodeId];
            }
        }
        return $blobsByNodeId;
    }

    /**
     * Marks the hits found in a passage of their text as coming without it, for the reason given
     * ({@see DriveContentSearchHit::PASSAGE_OMITTED_REASONS}); the hits stay
     *
     * @param array<int, DriveBlob> $currentBlobsByNodeId
     */
    public static function markPassagesOmitted(DriveContentSearchCandidates $driveContentSearchCandidates, array $currentBlobsByNodeId, string $passageOmittedReason): void
    {
        $blobsByNodeId = static::findBlobsOfPassageHits($driveContentSearchCandidates, $currentBlobsByNodeId);
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            if (isset($blobsByNodeId[$driveContentSearchCandidate->hit->driveNodeId]) && $driveContentSearchCandidate->hit->passage === null) {
                $driveContentSearchCandidate->hit->passageOmittedReason = $passageOmittedReason;
            }
        }
    }

    /** `settings.search.passagesBudgetMilliseconds` when not set */
    public const int DEFAULT_PASSAGES_BUDGET_MILLISECONDS = 1000;

    /** `settings.search.passageTextMaxBytes` when not set: the stored text of a hit is read up to this many bytes */
    public const int DEFAULT_PASSAGE_TEXT_MAX_BYTES = 512 * 1024;

    /** Milliseconds a search with a deadline keeps after its passages for the rest of its answer (lists, counts, JSON) */
    public const int SEARCH_DEADLINE_RESERVE_MILLISECONDS = 300;

    /**
     * The time a page's passages get to read their stored texts: `settings.search.passagesBudgetMilliseconds` (default
     * {@see DEFAULT_PASSAGES_BUDGET_MILLISECONDS}; 0 = no passage is read), within a request's deadline less
     * {@see SEARCH_DEADLINE_RESERVE_MILLISECONDS}
     */
    public static function findPassagesBudgetMilliseconds(): int
    {
        return max(0, (int)(static::readSearchSetting('passagesBudgetMilliseconds') ?? self::DEFAULT_PASSAGES_BUDGET_MILLISECONDS));
    }

    /** The bytes of a stored text a search reads for its passages: `settings.search.passageTextMaxBytes` (at least 64 KiB) */
    public static function findPassageTextMaxBytes(): int
    {
        return max(64 * 1024, (int)(static::readSearchSetting('passageTextMaxBytes') ?? self::DEFAULT_PASSAGE_TEXT_MAX_BYTES));
    }

    /** The `hrtime(true)` by which the passages of the page now cut are read */
    protected function findPassagesDeadlineAtNanoseconds(): int
    {
        $passagesDeadlineAtNanoseconds = hrtime(true) + static::findPassagesBudgetMilliseconds() * 1_000_000;
        if ($this->searchDeadlineAtNanoseconds !== null) {
            $passagesDeadlineAtNanoseconds = min($passagesDeadlineAtNanoseconds, $this->searchDeadlineAtNanoseconds - self::SEARCH_DEADLINE_RESERVE_MILLISECONDS * 1_000_000);
        }
        return $passagesDeadlineAtNanoseconds;
    }

    /**
     * @var int|null The `hrtime(true)` by which the request asked for its answer (`deadlineMilliseconds`), for the
     *     searches run inside {@see enableSearchDeadline()} / {@see restoreSearchDeadline()}; null = none
     */
    protected ?int $searchDeadlineAtNanoseconds = null;

    /**
     * Sets the deadline of the searches that follow (`hrtime(true)`, null = none) and answers the one before, for
     * {@see restoreSearchDeadline()} in `finally`: the passages are read only until shortly before it, further matches
     * and matched sentences are skipped past it
     */
    public function enableSearchDeadline(?int $searchDeadlineAtNanoseconds): ?int
    {
        $searchDeadlineBefore = $this->searchDeadlineAtNanoseconds;
        $this->searchDeadlineAtNanoseconds = $searchDeadlineAtNanoseconds;
        return $searchDeadlineBefore;
    }

    public function restoreSearchDeadline(?int $searchDeadlineBefore): void
    {
        $this->searchDeadlineAtNanoseconds = $searchDeadlineBefore;
    }

    /** Whether the request's deadline (less {@see SEARCH_DEADLINE_RESERVE_MILLISECONDS}) has passed, or its caller is gone */
    public function isSearchDeadlineSpent(): bool
    {
        if (DriveDocumentTextService::isCallerGone()) {
            return true;
        }
        return $this->searchDeadlineAtNanoseconds !== null
            && hrtime(true) >= $this->searchDeadlineAtNanoseconds - self::SEARCH_DEADLINE_RESERVE_MILLISECONDS * 1_000_000;
    }

    /** What the pages of a family's text are: SLIDE (presentations), SHEET (spreadsheets), else PAGE */
    public static function findPageKind(?string $family): string
    {
        return match ($family) {
            'PRESENTATION' => DriveContentSearchHit::PAGE_KIND_SLIDE,
            'SPREADSHEET' => DriveContentSearchHit::PAGE_KIND_SHEET,
            default => DriveContentSearchHit::PAGE_KIND_PAGE,
        };
    }

    protected function getDriveContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }

    protected function getDriveDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}

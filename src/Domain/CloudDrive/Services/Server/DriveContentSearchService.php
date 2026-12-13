<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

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
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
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

    /** A search slower than this many milliseconds logs its phases (warning) */
    public const int SLOW_SEARCH_MILLISECONDS = 1000;

    /**
     * One page of content search hits in the given spaces, or null when the content search is not available here.
     *
     * @param int[] $driveSpaceIds the searched spaces (the caller reads every one)
     * @param int[] $includeSystemOfSpaceIds the spaces whose system nodes are shown
     * @param bool $includeBelowCut answer the hits below the quality cut too (after the others, `isBelowCut`)
     */
    public function searchContentPage(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, int $offset, int $limit, bool $includeBelowCut = false): ?DriveContentSearchPage
    {
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if (!$driveContentIndexSettings->isActive() || trim($query) === '' || $driveSpaceIds === []) {
            return null;
        }
        $startedAt = hrtime(true);
        $phaseMilliseconds = [];
        $candidateLimit = max(self::MIN_CANDIDATES, min(self::MAX_CANDIDATES, ($offset + $limit) * 2));
        $queryTokens = DriveSparseTextEncoder::findQueryContentTokens($query);
        // the names first: they never wait for the index (a failing index still answers by name, without inContent)
        $nameRankedNodeIds = $this->findNameRankedNodeIds($query, $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, $candidateLimit);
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
            $driveQueryEmbedding = $driveContentIndexService->embedQueryWithinDeadline($query, $driveContentIndexSettings, $driveContentIndexSettings->meaningDeadlineMilliseconds / 1000);
            $phaseMilliseconds['embed'] = static::findElapsedMilliseconds($phaseStartedAt);
            $driveIndexQuery->denseVector = $driveQueryEmbedding->vector;
            $driveIndexQuery->denseScoreThreshold = $driveContentIndexSettings->denseScoreThreshold;
            $driveIndexQuery->candidateLimit = $candidateLimit;
            $driveIndexQuery->limit = $candidateLimit;
            $phaseStartedAt = hrtime(true);
            $driveIndexHits = $driveContentIndex->query($driveIndexQuery);
            // the words each candidate holds (several content words only: one word is held or not)
            $termCountsByNodeId = count($queryTokens) > 1
                ? $driveContentIndex->findTermCountsOfNodes($driveIndexQuery, array_map([DriveSparseTextEncoder::class, 'findTermId'], $queryTokens), $candidateLimit)
                : [];
            $phaseMilliseconds['index'] = static::findElapsedMilliseconds($phaseStartedAt);
        } catch (DriveContentIndexUnavailableException) {
            return null;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] content search failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
        $driveContentSearchPage = new DriveContentSearchPage();
        $driveContentSearchPage->isMeaningSearchAvailable = $driveIndexQuery->denseVector !== null;
        $driveContentSearchPage->meaningSkipped = $driveQueryEmbedding->isSkipped();
        $driveContentSearchPage->meaningSkippedReason = $driveQueryEmbedding->skippedReason;
        $driveContentSearchPage->queryTokens = $queryTokens;
        $indexHitsByNodeId = [];
        foreach ($driveIndexHits->getElements() as $driveIndexHit) {
            $indexHitsByNodeId[$driveIndexHit->payload->driveNodeId] = $driveIndexHit;
        }
        $fusedScores = static::fuseRanks(array_keys($indexHitsByNodeId), $nameRankedNodeIds, $driveContentIndexSettings->contentWeight, $driveContentIndexSettings->nameWeight);
        $phaseStartedAt = hrtime(true);
        $acceptedNodesById = $this->findAcceptedNodesById(array_keys($fusedScores), $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds);
        $currentBlobsByNodeId = $this->findCurrentBlobsOfNodes(array_keys($indexHitsByNodeId));
        $phaseMilliseconds['accept'] = static::findElapsedMilliseconds($phaseStartedAt);
        $nameRankedNodeIdSet = array_flip($nameRankedNodeIds);
        $foldedQuery = DriveNode::foldName($query);
        $driveContentSearchCandidates = new DriveContentSearchCandidates();
        foreach ($fusedScores as $driveNodeId => $fusedScore) {
            $driveNode = $acceptedNodesById[$driveNodeId] ?? null;
            if ($driveNode === null) {
                continue;
            }
            $driveIndexHit = $indexHitsByNodeId[$driveNodeId] ?? null;
            // a hit from an older version (the index not yet caught up) counts only when its name matched
            if ($driveIndexHit !== null && ($currentBlobsByNodeId[$driveNodeId] ?? null)?->id !== $driveIndexHit->payload->driveBlobId) {
                $driveIndexHit = null;
            }
            $isNameHit = isset($nameRankedNodeIdSet[$driveNodeId]);
            if ($driveIndexHit === null && !$isNameHit) {
                continue;
            }
            $wordCoverage = static::findWordCoverage($driveIndexHit, count($queryTokens), $termCountsByNodeId[$driveNodeId] ?? null);
            $rankClass = static::findRankClass($driveNode, $isNameHit, $driveIndexHit, $foldedQuery, count($queryTokens), $wordCoverage);
            if ($rankClass === null) {
                continue;
            }
            if (!$isNameHit && static::isFactsMeaningOnlyHit($driveIndexHit) && $driveIndexHit->denseScore < $driveContentIndexSettings->factsMeaningScoreFloor) {
                continue;
            }
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $driveNodeId;
            $driveContentSearchHit->score = $fusedScore;
            $driveContentSearchHit->rankClass = $rankClass;
            $driveContentSearchHit->matchedBy = $isNameHit && in_array($rankClass, [DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], true)
                ? DriveContentSearchHit::MATCHED_BY_NAME
                : static::findMatchedBy($driveIndexHit);
            $driveContentSearchHit->matchedPart = static::findMatchedPart($driveIndexHit);
            $driveContentSearchCandidate = DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, $wordCoverage);
            $driveContentSearchCandidates->add($driveContentSearchCandidate);
        }
        if ($driveContentIndexSettings->isQualityCutEnabled) {
            static::markHitsBelowQualityCut($driveContentSearchCandidates, $driveContentIndexSettings);
            $driveContentSearchPage->isQualityCutApplied = true;
        }
        $rankClassOrder = array_flip(DriveContentSearchHit::RANK_CLASSES);
        // above the cut first, then by class, then by fused score (the fused order is kept inside a class)
        $fusedPositions = array_flip(array_keys($fusedScores));
        $driveContentSearchCandidates->sort(static fn (DriveContentSearchCandidate $first, DriveContentSearchCandidate $second): int => [$first->hit->isBelowCut, $rankClassOrder[$first->hit->rankClass], $fusedPositions[$first->hit->driveNodeId]]
            <=> [$second->hit->isBelowCut, $rankClassOrder[$second->hit->rankClass], $fusedPositions[$second->hit->driveNodeId]]);
        $shownCandidates = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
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
        $this->addPassagesOfPage($pageCandidates, $currentBlobsByNodeId);
        $this->addCaptionMatchesOfPage($pageCandidates, $query);
        $phaseMilliseconds['passages'] = static::findElapsedMilliseconds($phaseStartedAt);
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveContentSearchPage->hits->add($driveContentSearchHit);
        }
        $phaseMilliseconds['total'] = static::findElapsedMilliseconds($startedAt);
        $driveContentSearchPage->phaseTimings = implode(' ', array_map(static fn (string $phase, int $milliseconds): string => $phase . '=' . $milliseconds, array_keys($phaseMilliseconds), $phaseMilliseconds));
        $this->logPhaseTimings($driveContentSearchPage, $phaseMilliseconds['total'], $driveContentSearchCandidates->count());
        return $driveContentSearchPage;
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
     * MEANING hit needs `meaningMinScore` and at most `meaningRelativeMargin` below the best meaning (similarity) of any
     * hit of the search; a SOME_WORDS
     * hit needs `minWordCoverage` and at most `maxWordCoverageGap` below the best word coverage of the search.
     *
     * @param DriveContentSearchCandidates $driveContentSearchCandidates the candidates of one search
     */
    public static function markHitsBelowQualityCut(DriveContentSearchCandidates $driveContentSearchCandidates, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $bestMeaningScore = 0.0;
        $bestWordCoverage = 0.0;
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $bestWordCoverage = max($bestWordCoverage, $driveContentSearchCandidate->wordCoverage);
            // the best meaning of the whole search, hits found by words too: a weak meaning hit is weak beside them
            if ($driveContentSearchCandidate->indexHit !== null && $driveContentSearchCandidate->indexHit->isDenseMatch) {
                $bestMeaningScore = max($bestMeaningScore, (float)$driveContentSearchCandidate->indexHit->denseScore);
            }
        }
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            if ($driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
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
        $driveSpaceIds = array_values(array_unique(array_map('intval', $driveSpaceIds)));
        if ($driveSpaceIds === []) {
            return 0;
        }
        try {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            if (!$driveBlobDerivativesService->isDerivativesTablePresent()) {
                return null;
            }
            $derivativesTable = DBDriveBlobDerivativeModel::getTableName();
            $pictureTypes = DriveBlobDerivativesService::PICTURE_SOURCE_CONTENT_TYPES;
            $parameters = [...$driveSpaceIds];
            $sql = 'SELECT count(*) FROM "' . DBDriveNodeModel::getTableName() . '" "node"
                 JOIN "' . DBDriveFileVersionModel::getTableName() . '" "version" ON "version"."id" = "node"."currentVersionId"
                 JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "version"."driveBlobId"
                 WHERE "node"."driveSpaceId" IN (' . implode(', ', array_fill(0, count($driveSpaceIds), '?')) . ') AND "node"."trashedAt" IS NULL';
            $includeSystemOfSpaceIds = array_values(array_intersect(array_map('intval', $includeSystemOfSpaceIds), $driveSpaceIds));
            if ($includeSystemOfSpaceIds === []) {
                $sql .= ' AND "node"."isSystem" = FALSE';
            } else {
                $sql .= ' AND ("node"."isSystem" = FALSE OR "node"."driveSpaceId" IN (' . implode(', ', array_fill(0, count($includeSystemOfSpaceIds), '?')) . '))';
                $parameters = [...$parameters, ...$includeSystemOfSpaceIds];
            }
            if ($driveNodeListQuery->belowFolderNodeId !== null && count($driveSpaceIds) === 1) {
                $belowFolderNodeIds = $this->getDriveNodesService()->findFolderSubtreeIdsOfSpaceId($driveSpaceIds[0], $driveNodeListQuery->belowFolderNodeId);
                if ($belowFolderNodeIds === []) {
                    return 0;
                }
                $sql .= ' AND "node"."parentNodeId" IN (' . implode(', ', array_fill(0, count($belowFolderNodeIds), '?')) . ')';
                array_push($parameters, ...array_map('intval', $belowFolderNodeIds));
            }
            $sql .= ' AND "blob"."state" = ? AND (
                    (lower(split_part("blob"."contentType", \';\', 1)) IN (' . implode(', ', array_fill(0, count($pictureTypes), '?')) . ')
                        AND ("node"."description" IS NULL OR btrim("node"."description") = \'\')
                        AND ("node"."tags" IS NULL OR btrim("node"."tags") = \'\')
                        AND NOT EXISTS (SELECT 1 FROM "' . $derivativesTable . '" "caption" WHERE "caption"."driveBlobId" = "blob"."id" AND "caption"."kind" = ? AND "caption"."variant" = ? AND "caption"."state" = ?))
                    OR EXISTS (SELECT 1 FROM "' . $derivativesTable . '" "textState" WHERE "textState"."driveBlobId" = "blob"."id" AND "textState"."kind" = ? AND "textState"."variant" = ? AND "textState"."failureReasonCode" = ?))';
            $parameters = [
                ...$parameters, DriveBlob::STATE_RELEASED, ...$pictureTypes,
                DriveBlobDerivative::KIND_CAPTION, DriveBlobDerivative::VARIANT_CAPTION, DriveBlobDerivative::STATE_READY,
                DriveBlobDerivative::KIND_TEXT_STATE, DriveBlobDerivative::VARIANT_TEXT_STATE, DriveDocumentText::REASON_NO_TEXT_LAYER,
            ];
            return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne($sql, $parameters);
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] count of unreadable files failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
    }

    /**
     * The passages of a page's content hits from the stored texts, read together (one parallel round on a store that
     * reads several objects at once, {@see DriveDocumentTextService::findTextsOfBlobs()}); a passage only when the stored
     * text is the one the point was made from. Page, its kind (PAGE, SLIDE, SHEET) and the line where known.
     *
     * @param DriveContentSearchCandidates $pageCandidates the page's hits
     * @param array<int, DriveBlob> $currentBlobsByNodeId
     */
    protected function addPassagesOfPage(DriveContentSearchCandidates $pageCandidates, array $currentBlobsByNodeId): void
    {
        $blobsByNodeId = [];
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            if ($driveIndexHit instanceof DriveIndexHit && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_CONTENT
                && isset($currentBlobsByNodeId[$driveContentSearchHit->driveNodeId])) {
                $blobsByNodeId[$driveContentSearchHit->driveNodeId] = $currentBlobsByNodeId[$driveContentSearchHit->driveNodeId];
            }
        }
        if ($blobsByNodeId === []) {
            return;
        }
        $driveBlobDocumentTexts = $this->getDriveDocumentTextService()->findTextsOfBlobs(array_values($blobsByNodeId));
        foreach ($pageCandidates->getElements() as $driveContentSearchCandidate) {
            $driveContentSearchHit = $driveContentSearchCandidate->hit;
            $driveIndexHit = $driveContentSearchCandidate->indexHit;
            $driveBlob = $blobsByNodeId[$driveContentSearchHit->driveNodeId] ?? null;
            $driveDocumentText = $driveBlob !== null ? $driveBlobDocumentTexts->findTextOfBlob((int)$driveBlob->id) : null;
            if (!$driveDocumentText instanceof DriveDocumentText || !$driveDocumentText->isReady() || $driveDocumentText->textSha256 !== $driveIndexHit->payload->textSha256) {
                continue;
            }
            $passage = $driveDocumentText->findPassage((int)$driveIndexHit->payload->textStart, (int)$driveIndexHit->payload->textLength, self::PASSAGE_CHARACTERS);
            $driveContentSearchHit->passage = $passage !== '' ? $passage : null;
            // a page only where the document has pages (a text file is one page)
            $hasPages = count($driveDocumentText->pageTexts) > 1;
            $driveContentSearchHit->page = $hasPages ? $driveIndexHit->payload->page : null;
            $driveContentSearchHit->pageKind = $driveContentSearchHit->page !== null ? static::findPageKind($driveIndexHit->payload->family) : null;
            $driveContentSearchHit->line = !$hasPages ? $driveDocumentText->findLineOfOffset((int)$driveIndexHit->payload->textStart) : null;
            $driveContentSearchHit->isReadByOcr = $driveDocumentText->isPageReadByOcr($driveIndexHit->payload->page);
        }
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

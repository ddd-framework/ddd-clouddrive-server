<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchPage;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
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

    /**
     * One page of content search hits in the given spaces, or null when the content search is not available here.
     *
     * @param int[] $driveSpaceIds the searched spaces (the caller reads every one)
     * @param int[] $includeSystemOfSpaceIds the spaces whose system nodes are shown
     */
    public function searchContentPage(string $query, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, int $offset, int $limit): ?DriveContentSearchPage
    {
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if (!$driveContentIndexSettings->isActive() || trim($query) === '' || $driveSpaceIds === []) {
            return null;
        }
        $candidateLimit = max(self::MIN_CANDIDATES, min(self::MAX_CANDIDATES, ($offset + $limit) * 2));
        try {
            $driveContentIndexService = $this->getDriveContentIndexService();
            $driveContentIndex = $driveContentIndexService->createContentIndex($driveContentIndexSettings, DriveContentIndexService::SEARCH_ENGINE_TIMEOUT_SECONDS);
            if (!$driveContentIndex->isAvailable()) {
                return null;
            }
            $driveIndexQuery = new DriveIndexQuery();
            $driveIndexQuery->tenantId = $driveContentIndex->getTenantId();
            $driveIndexQuery->driveSpaceIds = array_values(array_map('intval', $driveSpaceIds));
            $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encode($query);
            $driveIndexQuery->denseVector = $driveContentIndexService->embedQuery($query, $driveContentIndexSettings);
            $driveIndexQuery->denseScoreThreshold = $driveContentIndexSettings->denseScoreThreshold;
            $driveIndexQuery->candidateLimit = $candidateLimit;
            $driveIndexQuery->limit = $candidateLimit;
            $driveIndexHits = $driveContentIndex->query($driveIndexQuery);
        } catch (DriveContentIndexUnavailableException) {
            return null;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] content search failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
        $driveContentSearchPage = new DriveContentSearchPage();
        $driveContentSearchPage->isMeaningSearchAvailable = $driveIndexQuery->denseVector !== null;
        $nameRankedNodeIds = $this->findNameRankedNodeIds($query, $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds, $candidateLimit);
        $indexHitsByNodeId = [];
        foreach ($driveIndexHits->getElements() as $driveIndexHit) {
            $indexHitsByNodeId[$driveIndexHit->payload->driveNodeId] = $driveIndexHit;
        }
        $fusedScores = static::fuseRanks(array_keys($indexHitsByNodeId), $nameRankedNodeIds, $driveContentIndexSettings->contentWeight, $driveContentIndexSettings->nameWeight);
        $acceptedNodeIds = $this->findAcceptedNodeIds(array_keys($fusedScores), $driveNodeListQuery, $driveSpaceIds, $includeSystemOfSpaceIds);
        $currentBlobsByNodeId = $this->findCurrentBlobsOfNodes(array_keys($indexHitsByNodeId));
        $nameRankedNodeIdSet = array_flip($nameRankedNodeIds);
        $orderedHits = [];
        foreach ($fusedScores as $driveNodeId => $fusedScore) {
            if (!isset($acceptedNodeIds[$driveNodeId])) {
                continue;
            }
            $driveIndexHit = $indexHitsByNodeId[$driveNodeId] ?? null;
            // a hit from an older version (the index not yet caught up) counts only when its name matched
            if ($driveIndexHit !== null && ($currentBlobsByNodeId[$driveNodeId] ?? null)?->id !== $driveIndexHit->payload->driveBlobId) {
                $driveIndexHit = null;
            }
            if ($driveIndexHit === null && !isset($nameRankedNodeIdSet[$driveNodeId])) {
                continue;
            }
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $driveNodeId;
            $driveContentSearchHit->score = $fusedScore;
            $driveContentSearchHit->matchedBy = static::findMatchedBy($driveIndexHit);
            $orderedHits[] = [$driveContentSearchHit, $driveIndexHit];
        }
        $driveContentSearchPage->hasMore = count($orderedHits) > $offset + $limit;
        foreach (array_slice($orderedHits, $offset, $limit) as [$driveContentSearchHit, $driveIndexHit]) {
            if ($driveIndexHit instanceof DriveIndexHit && $driveIndexHit->payload->kind === DriveIndexPointPayload::KIND_CONTENT) {
                $this->addPassage($driveContentSearchHit, $driveIndexHit, $currentBlobsByNodeId[$driveContentSearchHit->driveNodeId]);
            }
            $driveContentSearchPage->hits->add($driveContentSearchHit);
        }
        return $driveContentSearchPage;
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

    /** MEANING, WORDS or NAME: the words found in the text first (the reader sees them), then the meaning, else the name */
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
     * The candidates PostgreSQL accepts: in the searched spaces, not trashed, system nodes only where shown, matching
     * the request's filters.
     *
     * @param int[] $candidateNodeIds
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @return array<int, true> accepted node ids (method-local set)
     */
    protected function findAcceptedNodeIds(array $candidateNodeIds, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds): array
    {
        $acceptedNodeIds = [];
        foreach (array_chunk($candidateNodeIds, DriveNodeListQuery::MAX_NODE_IDS) as $candidateNodeIdBatch) {
            $acceptListQuery = clone $driveNodeListQuery;
            $acceptListQuery->nameQuery = null;
            $acceptListQuery->driveNodeIds = $candidateNodeIdBatch;
            $acceptListQuery->offset = 0;
            $acceptListQuery->limit = count($candidateNodeIdBatch);
            foreach ($this->getDriveNodesService()->findNodesOfSpacesByListQuery($driveSpaceIds, $acceptListQuery, $includeSystemOfSpaceIds)->getElements() as $driveNode) {
                $acceptedNodeIds[(int)$driveNode->id] = true;
            }
        }
        return $acceptedNodeIds;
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

    /** The passage of a content hit from the stored text, when it is the text the point was made from */
    protected function addPassage(DriveContentSearchHit $driveContentSearchHit, DriveIndexHit $driveIndexHit, DriveBlob $driveBlob): void
    {
        $driveDocumentText = $this->getDriveDocumentTextService()->findTextOfBlob($driveBlob);
        if (!$driveDocumentText instanceof DriveDocumentText || !$driveDocumentText->isReady() || $driveDocumentText->textSha256 !== $driveIndexHit->payload->textSha256) {
            return;
        }
        $passage = $driveDocumentText->findPassage((int)$driveIndexHit->payload->textStart, (int)$driveIndexHit->payload->textLength, self::PASSAGE_CHARACTERS);
        $driveContentSearchHit->passage = $passage !== '' ? $passage : null;
        // a page only where the document has pages (a text file is one page)
        $driveContentSearchHit->page = count($driveDocumentText->pageTexts) > 1 ? $driveIndexHit->payload->page : null;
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

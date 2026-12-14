<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHits;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoint;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * The engine `qdrant`: one collection per tenant slot (`<prefix>_<tenant id>_<slot>`) with a named dense vector
 * `dense` (cosine, int8 scalar quantisation) and a sparse vector `sparse` (IDF by the engine). Tenant isolation is
 * enforced here, not by the caller: every point gets the tenant in its payload, every query, count and delete carries
 * the must-condition `tenantId = <this tenant>` ({@see buildTenantFilter()}), and every hit whose payload names
 * another tenant is dropped. The URL is a platform value, the key a secret of the platform or the tenant.
 */
#[Exclude]
class DriveQdrantContentIndex implements DriveContentIndex, DriveIndexPointReader, DriveMeaningBacklogReader, DriveCollectionInspector
{
    public const string DENSE_VECTOR_NAME = 'dense';

    public const string SPARSE_VECTOR_NAME = 'sparse';

    /** Payload fields with an index (filters of the search, the deletes) and their type */
    public const array INDEXED_PAYLOAD_FIELDS = [
        'driveSpaceId' => 'integer', 'driveNodeId' => 'integer', 'ancestorNodeIds' => 'integer', 'kind' => 'keyword',
        'family' => 'keyword', 'modifiedAt' => 'integer',
    ];

    protected ?HttpClientInterface $httpClient = null;

    public function __construct(
        protected string $baseUrl,
        protected ?string $apiKey,
        protected string $collectionName,
        protected string $tenantId,
        protected float $timeoutSeconds = 10.0
    ) {
        if ($tenantId === '') {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_NOT_CONFIGURED, 'an index without a tenant');
        }
    }

    public function isAvailable(): bool
    {
        try {
            return $this->request('GET', '/collections/' . rawurlencode($this->collectionName), null, true) !== null;
        } catch (DriveContentIndexUnavailableException) {
            return false;
        }
    }

    public function findCollectionDenseDimensions(): ?int
    {
        $answer = $this->request('GET', '/collections/' . rawurlencode($this->collectionName), null, true);
        if ($answer === null) {
            return null;
        }
        $vectors = $answer['result']['config']['params']['vectors'] ?? [];
        return is_array($vectors) && isset($vectors[self::DENSE_VECTOR_NAME]['size']) ? (int)$vectors[self::DENSE_VECTOR_NAME]['size'] : 0;
    }

    public function provisionCollection(int $dimensions): void
    {
        if ($this->request('GET', '/collections/' . rawurlencode($this->collectionName), null, true) === null) {
            $this->request('PUT', '/collections/' . rawurlencode($this->collectionName), [
                'vectors' => [self::DENSE_VECTOR_NAME => ['size' => $dimensions, 'distance' => 'Cosine', 'on_disk' => true]],
                'sparse_vectors' => [self::SPARSE_VECTOR_NAME => ['modifier' => 'idf']],
                'quantization_config' => ['scalar' => ['type' => 'int8', 'always_ram' => true]],
                'on_disk_payload' => true,
            ]);
        }
        $this->request('PUT', '/collections/' . rawurlencode($this->collectionName) . '/index?wait=true', [
            'field_name' => 'tenantId', 'field_schema' => ['type' => 'keyword', 'is_tenant' => true],
        ]);
        foreach (self::INDEXED_PAYLOAD_FIELDS as $fieldName => $fieldType) {
            $this->request('PUT', '/collections/' . rawurlencode($this->collectionName) . '/index?wait=true', ['field_name' => $fieldName, 'field_schema' => $fieldType]);
        }
    }

    public function dropCollection(): void
    {
        $this->request('DELETE', '/collections/' . rawurlencode($this->collectionName), null, true);
    }

    public function upsertPoints(DriveIndexPoints $driveIndexPoints): void
    {
        $points = [];
        foreach ($driveIndexPoints->getElements() as $driveIndexPoint) {
            // the tenant is this instance's, whatever the point said
            $driveIndexPoint->payload->tenantId = $this->tenantId;
            $vectors = [];
            if ($driveIndexPoint->denseVector !== null) {
                $vectors[self::DENSE_VECTOR_NAME] = array_values($driveIndexPoint->denseVector);
            }
            if (!$driveIndexPoint->sparseVector->isEmpty()) {
                $vectors[self::SPARSE_VECTOR_NAME] = ['indices' => $driveIndexPoint->sparseVector->indices, 'values' => $driveIndexPoint->sparseVector->values];
            }
            $points[] = ['id' => $driveIndexPoint->pointId, 'vector' => (object)$vectors, 'payload' => $driveIndexPoint->payload->toEnginePayload()];
        }
        foreach (array_chunk($points, 64) as $pointBatch) {
            $this->request('PUT', '/collections/' . rawurlencode($this->collectionName) . '/points?wait=true', ['points' => $pointBatch]);
        }
    }

    public function deletePointsOfNode(int $driveNodeId, array $keptPointIds = []): void
    {
        $filter = $this->buildTenantFilter([['key' => 'driveNodeId', 'match' => ['value' => $driveNodeId]]]);
        if ($keptPointIds !== []) {
            $filter['must_not'] = [['has_id' => array_values($keptPointIds)]];
        }
        $this->deleteByFilter($filter);
    }

    public function deletePointsBelowFolder(int $folderNodeId): void
    {
        $this->deleteByFilter($this->buildTenantFilter([['key' => 'ancestorNodeIds', 'match' => ['any' => [$folderNodeId]]]]));
    }

    public function deletePointsOfSpace(int $driveSpaceId): void
    {
        $this->deleteByFilter($this->buildTenantFilter([['key' => 'driveSpaceId', 'match' => ['value' => $driveSpaceId]]]));
    }

    public function countPointsOfNode(int $driveNodeId): int
    {
        $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/count', [
            'filter' => $this->buildTenantFilter([['key' => 'driveNodeId', 'match' => ['value' => $driveNodeId]]]), 'exact' => true,
        ]);
        return (int)($answer['result']['count'] ?? 0);
    }

    public function query(DriveIndexQuery $driveIndexQuery): DriveIndexHits
    {
        $filter = $this->buildQueryFilter($driveIndexQuery);
        // the words and the meaning ranking at once (two requests in flight, read when both are under way)
        $sparseResponse = !$driveIndexQuery->sparseVector->isEmpty()
            ? $this->startGroupsQuery(['indices' => $driveIndexQuery->sparseVector->indices, 'values' => $driveIndexQuery->sparseVector->values], self::SPARSE_VECTOR_NAME, $filter, $driveIndexQuery->candidateLimit, null)
            : null;
        $denseResponse = $driveIndexQuery->denseVector !== null
            ? $this->startGroupsQuery(array_values($driveIndexQuery->denseVector), self::DENSE_VECTOR_NAME, $filter, $driveIndexQuery->candidateLimit, $driveIndexQuery->denseScoreThreshold, static::buildDenseSearchParams($driveIndexQuery))
            : null;
        $sparseRanking = $sparseResponse !== null ? static::readGroupsRanking($this->readResponse($sparseResponse, 'POST', 'points/query/groups')) : [];
        $denseRanking = $denseResponse !== null ? static::readGroupsRanking($this->readResponse($denseResponse, 'POST', 'points/query/groups')) : [];
        return static::fuseRankings($denseRanking, $sparseRanking, $driveIndexQuery->limit, $this->tenantId);
    }

    public function findFurtherPassagesOfNodes(DriveIndexQuery $driveIndexQuery, array $driveNodeIds, int $perNode, array $excludedPointIds = []): DriveIndexHits
    {
        $driveIndexHits = new DriveIndexHits();
        $driveNodeIds = array_values(array_unique(array_map('intval', $driveNodeIds)));
        if ($driveNodeIds === [] || $perNode < 1) {
            return $driveIndexHits;
        }
        $hasWords = !$driveIndexQuery->sparseVector->isEmpty();
        if (!$hasWords && $driveIndexQuery->denseVector === null) {
            return $driveIndexHits;
        }
        $filter = $this->buildTenantFilter([
            ['key' => 'driveSpaceId', 'match' => ['any' => array_values(array_map('intval', $driveIndexQuery->driveSpaceIds ?: [0]))]],
            ['key' => 'driveNodeId', 'match' => ['any' => $driveNodeIds]],
            ['key' => 'kind', 'match' => ['value' => DriveIndexPointPayload::KIND_CONTENT]],
        ]);
        if ($excludedPointIds !== []) {
            $filter['must_not'] = [['has_id' => array_values($excludedPointIds)]];
        }
        $body = [
            'query' => $hasWords ? ['indices' => $driveIndexQuery->sparseVector->indices, 'values' => $driveIndexQuery->sparseVector->values] : array_values($driveIndexQuery->denseVector),
            'using' => $hasWords ? self::SPARSE_VECTOR_NAME : self::DENSE_VECTOR_NAME, 'filter' => $filter, 'group_by' => 'driveNodeId',
            'group_size' => $perNode, 'limit' => count($driveNodeIds), 'with_payload' => true,
        ];
        if (!$hasWords) {
            $body['score_threshold'] = $driveIndexQuery->denseScoreThreshold;
            $denseSearchParams = static::buildDenseSearchParams($driveIndexQuery);
            if ($denseSearchParams !== []) {
                $body['params'] = $denseSearchParams;
            }
        }
        $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/query/groups', $body);
        foreach (is_array($answer['result']['groups'] ?? null) ? $answer['result']['groups'] : [] as $group) {
            foreach (is_array($group['hits'] ?? null) ? $group['hits'] : [] as $engineHit) {
                $payload = DriveIndexPointPayload::fromEnginePayload(is_array($engineHit['payload'] ?? null) ? $engineHit['payload'] : []);
                // the second fence: a point of another tenant or another node never counts
                if ($payload->tenantId !== $this->tenantId || !in_array($payload->driveNodeId, $driveNodeIds, true)) {
                    continue;
                }
                $driveIndexHit = new DriveIndexHit();
                $driveIndexHit->pointId = (string)($engineHit['id'] ?? '');
                $driveIndexHit->score = (float)($engineHit['score'] ?? 0.0);
                $driveIndexHit->isSparseMatch = $hasWords;
                $driveIndexHit->isDenseMatch = !$hasWords;
                $driveIndexHit->denseScore = $hasWords ? 0.0 : $driveIndexHit->score;
                $driveIndexHit->payload = $payload;
                $driveIndexHits->add($driveIndexHit);
            }
        }
        return $driveIndexHits;
    }

    public function findTermCountsOfNodes(DriveIndexQuery $driveIndexQuery, array $termIds, int $candidateLimit): array
    {
        $termIds = array_values(array_unique(array_map('intval', $termIds)));
        if ($termIds === []) {
            return [];
        }
        $filter = $this->buildQueryFilter($driveIndexQuery);
        $searches = [];
        foreach ($termIds as $termId) {
            $searches[] = [
                'query' => ['indices' => [$termId], 'values' => [1.0]], 'using' => self::SPARSE_VECTOR_NAME, 'filter' => $filter,
                'limit' => max(1, $candidateLimit), 'with_payload' => ['tenantId', 'driveNodeId'],
            ];
        }
        $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/query/batch', ['searches' => $searches]);
        $termCountsByNodeId = [];
        foreach (is_array($answer['result'] ?? null) ? $answer['result'] : [] as $termResult) {
            $nodeIdsOfTerm = [];
            foreach (is_array($termResult['points'] ?? null) ? $termResult['points'] : [] as $point) {
                $payload = is_array($point['payload'] ?? null) ? $point['payload'] : [];
                // the second fence: a point of another tenant never counts
                if (($payload['tenantId'] ?? null) !== $this->tenantId || (int)($payload['driveNodeId'] ?? 0) <= 0) {
                    continue;
                }
                $nodeIdsOfTerm[(int)$payload['driveNodeId']] = true;
            }
            foreach (array_keys($nodeIdsOfTerm) as $driveNodeId) {
                $termCountsByNodeId[$driveNodeId] = ($termCountsByNodeId[$driveNodeId] ?? 0) + 1;
            }
        }
        return $termCountsByNodeId;
    }

    public function countPointsWithoutDenseVector(?string $kind = null): int
    {
        $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/count', [
            'filter' => $this->buildWithoutDenseVectorFilter($kind), 'exact' => true,
        ]);
        return (int)($answer['result']['count'] ?? 0);
    }

    public function findSpaceIdsOfNodesWithoutDenseVector(int $limit): array
    {
        $spaceIdsByNodeId = [];
        $nextOffset = null;
        do {
            $body = ['filter' => $this->buildWithoutDenseVectorFilter(null), 'limit' => 256, 'with_payload' => ['tenantId', 'driveNodeId', 'driveSpaceId'], 'with_vector' => false];
            if ($nextOffset !== null) {
                $body['offset'] = $nextOffset;
            }
            $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/scroll', $body);
            foreach (is_array($answer['result']['points'] ?? null) ? $answer['result']['points'] : [] as $point) {
                $payload = is_array($point['payload'] ?? null) ? $point['payload'] : [];
                if (($payload['tenantId'] ?? null) === $this->tenantId && (int)($payload['driveNodeId'] ?? 0) > 0) {
                    $spaceIdsByNodeId[(int)$payload['driveNodeId']] = (int)($payload['driveSpaceId'] ?? 0);
                }
            }
            $nextOffset = $answer['result']['next_page_offset'] ?? null;
        } while ($nextOffset !== null && count($spaceIdsByNodeId) < $limit);
        return array_slice($spaceIdsByNodeId, 0, max(0, $limit), true);
    }

    /**
     * The filter of the tenant's points without the dense vector (Qdrant 1.13 or later: `has_vector`), optionally of
     * one kind; the passages left without one on purpose (`isDenseSkipped`) are not among them
     *
     * @return array<string, mixed> engine filter (method-local wire shape)
     */
    protected function buildWithoutDenseVectorFilter(?string $kind): array
    {
        $filter = $this->buildTenantFilter($kind !== null ? [['key' => 'kind', 'match' => ['value' => $kind]]] : []);
        // a passage past chunk.maxDensePerFile has no meaning vector on purpose
        $filter['must_not'] = [['has_vector' => self::DENSE_VECTOR_NAME], ['key' => 'isDenseSkipped', 'match' => ['value' => true]]];
        return $filter;
    }

    /** Points one read of {@see findNodeIdsWithOwedMeaningVectors()} answers */
    public const int OWED_MEANING_SCROLL_LIMIT = 256;

    public function findNodeIdsWithOwedMeaningVectors(array $driveNodeIds): array
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn (int $driveNodeId): bool => $driveNodeId > 0)));
        if ($driveNodeIds === []) {
            return [];
        }
        $owingNodeIds = [];
        // a page of owed passages may all be one file's: the next read leaves the files found out (at most one read
        // per file, mostly one)
        for ($round = 0; $round < count($driveNodeIds); $round++) {
            $openNodeIds = array_values(array_diff($driveNodeIds, array_keys($owingNodeIds)));
            if ($openNodeIds === []) {
                break;
            }
            $filter = $this->buildWithoutDenseVectorFilter(DriveIndexPointPayload::KIND_CONTENT);
            $filter['must'][] = ['key' => 'driveNodeId', 'match' => ['any' => $openNodeIds]];
            $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/scroll', [
                'filter' => $filter, 'limit' => self::OWED_MEANING_SCROLL_LIMIT, 'with_payload' => ['tenantId', 'driveNodeId'], 'with_vector' => false,
            ]);
            $points = is_array($answer['result']['points'] ?? null) ? $answer['result']['points'] : [];
            $foundCount = count($owingNodeIds);
            foreach ($points as $point) {
                $payload = is_array($point['payload'] ?? null) ? $point['payload'] : [];
                if (($payload['tenantId'] ?? null) === $this->tenantId && in_array((int)($payload['driveNodeId'] ?? 0), $openNodeIds, true)) {
                    $owingNodeIds[(int)$payload['driveNodeId']] = true;
                }
            }
            if (count($points) < self::OWED_MEANING_SCROLL_LIMIT || count($owingNodeIds) === $foundCount) {
                break;
            }
        }
        return array_keys($owingNodeIds);
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function findPointsWithDenseVector(array $pointIds): DriveIndexPoints
    {
        $driveIndexPoints = new DriveIndexPoints();
        if ($pointIds === []) {
            return $driveIndexPoints;
        }
        $answer = $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points', [
            'ids' => array_values($pointIds), 'with_payload' => true, 'with_vector' => [self::DENSE_VECTOR_NAME],
        ]);
        foreach (is_array($answer['result'] ?? null) ? $answer['result'] : [] as $point) {
            $payload = is_array($point['payload'] ?? null) ? $point['payload'] : [];
            // the second fence: a point of another tenant is never answered
            if (($payload['tenantId'] ?? null) !== $this->tenantId) {
                continue;
            }
            $driveIndexPoint = new DriveIndexPoint();
            $driveIndexPoint->pointId = (string)($point['id'] ?? '');
            $driveIndexPoint->payload = DriveIndexPointPayload::fromEnginePayload($payload);
            $denseVector = $point['vector'][self::DENSE_VECTOR_NAME] ?? null;
            $driveIndexPoint->denseVector = is_array($denseVector) && $denseVector !== [] ? array_values(array_map('floatval', $denseVector)) : null;
            $driveIndexPoints->add($driveIndexPoint);
        }
        return $driveIndexPoints;
    }

    /**
     * Reciprocal rank fusion (k 60) of the dense and the sparse ranking, one hit per node (its best point); a hit of
     * another tenant is dropped (the filter already excludes it; this is the second fence).
     *
     * @param array<int, array<string, mixed>> $denseRanking engine hits in rank order (method-local wire shape)
     * @param array<int, array<string, mixed>> $sparseRanking engine hits in rank order (method-local wire shape)
     */
    public static function fuseRankings(array $denseRanking, array $sparseRanking, int $limit, string $tenantId): DriveIndexHits
    {
        $hitsByNodeId = [];
        foreach (['dense' => $denseRanking, 'sparse' => $sparseRanking] as $rankingName => $ranking) {
            foreach (array_values($ranking) as $rank => $engineHit) {
                $payload = DriveIndexPointPayload::fromEnginePayload(is_array($engineHit['payload'] ?? null) ? $engineHit['payload'] : []);
                if ($payload->tenantId !== $tenantId || $payload->driveNodeId <= 0) {
                    continue;
                }
                $driveIndexHit = $hitsByNodeId[$payload->driveNodeId] ?? null;
                if ($driveIndexHit === null) {
                    $driveIndexHit = new DriveIndexHit();
                    $driveIndexHit->pointId = (string)($engineHit['id'] ?? '');
                    $driveIndexHit->payload = $payload;
                    $hitsByNodeId[$payload->driveNodeId] = $driveIndexHit;
                }
                $driveIndexHit->score += 1.0 / (60 + $rank + 1);
                if ($rankingName === 'dense') {
                    $driveIndexHit->isDenseMatch = true;
                    $driveIndexHit->denseScore = (float)($engineHit['score'] ?? 0.0);
                    $driveIndexHit->pointId = (string)($engineHit['id'] ?? $driveIndexHit->pointId);
                    $driveIndexHit->payload = $payload;
                } else {
                    $driveIndexHit->isSparseMatch = true;
                    // a passage holding the query's words wins: the reader sees why the file was found
                    if ($payload->kind === DriveIndexPointPayload::KIND_CONTENT) {
                        $driveIndexHit->pointId = (string)($engineHit['id'] ?? $driveIndexHit->pointId);
                        $driveIndexHit->payload = $payload;
                    }
                }
            }
        }
        uasort($hitsByNodeId, static fn (DriveIndexHit $first, DriveIndexHit $second): int => $second->score <=> $first->score);
        $driveIndexHits = new DriveIndexHits();
        foreach (array_slice($hitsByNodeId, 0, max(1, $limit), true) as $driveIndexHit) {
            $driveIndexHits->add($driveIndexHit);
        }
        return $driveIndexHits;
    }

    /**
     * The filter of every read and delete: the must-condition on this tenant first, then the caller's conditions.
     *
     * @param array<int, array<string, mixed>> $mustConditions engine conditions (method-local wire shape)
     * @return array<string, mixed>
     */
    public function buildTenantFilter(array $mustConditions = []): array
    {
        return ['must' => [['key' => 'tenantId', 'match' => ['value' => $this->tenantId]], ...$mustConditions]];
    }

    /** @return array<string, mixed> the engine filter of a query (method-local wire shape) */
    protected function buildQueryFilter(DriveIndexQuery $driveIndexQuery): array
    {
        $mustConditions = [['key' => 'driveSpaceId', 'match' => ['any' => array_values(array_map('intval', $driveIndexQuery->driveSpaceIds ?: [0]))]]];
        if ($driveIndexQuery->families !== []) {
            $mustConditions[] = ['key' => 'family', 'match' => ['any' => array_values($driveIndexQuery->families)]];
        }
        if ($driveIndexQuery->modifiedFrom !== null || $driveIndexQuery->modifiedTo !== null) {
            $range = [];
            if ($driveIndexQuery->modifiedFrom !== null) {
                $range['gte'] = $driveIndexQuery->modifiedFrom;
            }
            if ($driveIndexQuery->modifiedTo !== null) {
                $range['lte'] = $driveIndexQuery->modifiedTo;
            }
            $mustConditions[] = ['key' => 'modifiedAt', 'range' => $range];
        }
        if ($driveIndexQuery->belowFolderNodeId !== null) {
            // a search below a folder: only the points of files in its subtree, so the folder's files are not lost
            // among the best points of the whole space
            $mustConditions[] = ['key' => 'ancestorNodeIds', 'match' => ['any' => [(int)$driveIndexQuery->belowFolderNodeId]]];
        }
        $filter = $this->buildTenantFilter($mustConditions);
        if ($driveIndexQuery->excludedNodeIds !== []) {
            $filter['must_not'] = [['key' => 'driveNodeId', 'match' => ['any' => array_values(array_map('intval', $driveIndexQuery->excludedNodeIds))]]];
        }
        return $filter;
    }

    /**
     * @param array<string, mixed>|float[] $queryVector
     * @param array<string, mixed> $filter
     * @return array<int, array<string, mixed>> the best point per node, in rank order (method-local wire shape)
     */
    protected function queryGroupsByNode(array $queryVector, string $vectorName, array $filter, int $limit, ?float $scoreThreshold): array
    {
        return static::readGroupsRanking($this->readResponse($this->startGroupsQuery($queryVector, $vectorName, $filter, $limit, $scoreThreshold), 'POST', 'points/query/groups'));
    }

    /**
     * Starts one grouped query (the request is sent, not read: several run at once)
     *
     * @param array<int|string, mixed> $queryVector
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $searchParams the engine's search parameters ({@see buildDenseSearchParams()}; wire shape)
     * @throws DriveContentIndexUnavailableException
     */
    protected function startGroupsQuery(array $queryVector, string $vectorName, array $filter, int $limit, ?float $scoreThreshold, array $searchParams = []): ResponseInterface
    {
        $body = ['query' => $queryVector, 'using' => $vectorName, 'filter' => $filter, 'group_by' => 'driveNodeId', 'group_size' => 1, 'limit' => max(1, $limit), 'with_payload' => true];
        if ($scoreThreshold !== null) {
            $body['score_threshold'] = $scoreThreshold;
        }
        if ($searchParams !== []) {
            $body['params'] = $searchParams;
        }
        return $this->startRequest('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/query/groups', $body);
    }

    /**
     * The engine's search parameters of a meaning query (3.15.6): the graph breadth `hnsw_ef`, and the candidates taken
     * by the int8 copy `oversampling` times over and ranked again by the full vectors (`rescore`); or `exact`. Empty
     * with neither set: the engine's defaults, as up to 3.15.5 (they ranked by the int8 copy only and lost the best
     * passage of a query far from every file)
     *
     * @return array<string, mixed> the `params` of the engine's request (wire shape, method-local)
     */
    public static function buildDenseSearchParams(DriveIndexQuery $driveIndexQuery): array
    {
        if ($driveIndexQuery->isDenseExact) {
            return ['exact' => true];
        }
        $searchParams = [];
        if ($driveIndexQuery->denseHnswEf > 0) {
            $searchParams['hnsw_ef'] = $driveIndexQuery->denseHnswEf;
        }
        if ($driveIndexQuery->denseOversampling > 0.0) {
            $searchParams['quantization'] = ['rescore' => true, 'oversampling' => $driveIndexQuery->denseOversampling];
        }
        return $searchParams;
    }

    /**
     * The best hit of each group of a grouped query's answer, in the engine's order
     *
     * @param array<string, mixed>|null $answer
     * @return array<int, array<string, mixed>> engine hits (wire shape, method-local)
     */
    protected static function readGroupsRanking(?array $answer): array
    {
        $ranking = [];
        foreach (is_array($answer['result']['groups'] ?? null) ? $answer['result']['groups'] : [] as $group) {
            $bestHit = $group['hits'][0] ?? null;
            if (is_array($bestHit)) {
                $ranking[] = $bestHit;
            }
        }
        return $ranking;
    }

    /** @param array<string, mixed> $filter */
    protected function deleteByFilter(array $filter): void
    {
        $this->request('POST', '/collections/' . rawurlencode($this->collectionName) . '/points/delete?wait=true', ['filter' => $filter], true);
    }

    /**
     * One call of the engine's REST API; null for a 404 when `$isMissingAllowed`.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|null the decoded answer (engine wire shape, method-local)
     * @throws DriveContentIndexUnavailableException
     */
    protected function request(string $method, string $path, ?array $body = null, bool $isMissingAllowed = false): ?array
    {
        return $this->readResponse($this->startRequest($method, $path, $body), $method, $path, $isMissingAllowed);
    }

    /**
     * Sends one call of the engine's REST API without waiting for its answer ({@see readResponse()} reads it)
     *
     * @param array<string, mixed>|null $body
     * @throws DriveContentIndexUnavailableException
     */
    protected function startRequest(string $method, string $path, ?array $body = null): ResponseInterface
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['api-key'] = $this->apiKey;
        }
        $options = ['headers' => $headers, 'timeout' => $this->timeoutSeconds, 'max_duration' => $this->timeoutSeconds * 2];
        if ($body !== null) {
            $options['json'] = $body;
        }
        try {
            return $this->getHttpClient()->request($method, $this->baseUrl . $path, $options);
        } catch (Throwable $throwable) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, $throwable->getMessage());
        }
    }

    /**
     * The answer of a call started by {@see startRequest()}; null for a 404 when `$isMissingAllowed`
     *
     * @return array<string, mixed>|null the decoded answer (engine wire shape, method-local)
     * @throws DriveContentIndexUnavailableException
     */
    protected function readResponse(ResponseInterface $response, string $method, string $path, bool $isMissingAllowed = false): ?array
    {
        try {
            $statusCode = $response->getStatusCode();
            if ($statusCode === 404 && $isMissingAllowed) {
                return null;
            }
            if ($statusCode === 404) {
                throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_NOT_PROVISIONED, "collection {$this->collectionName} not found");
            }
            if ($statusCode >= 300) {
                throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, "{$method} {$path} answered {$statusCode}: " . substr($response->getContent(false), 0, 300));
            }
            $decoded = json_decode($response->getContent(false), true);
            return is_array($decoded) ? $decoded : [];
        } catch (DriveContentIndexUnavailableException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, $throwable->getMessage());
        }
    }

    protected function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient ??= HttpClient::create();
    }

    public function setHttpClient(HttpClientInterface $httpClient): void
    {
        $this->httpClient = $httpClient;
    }
}

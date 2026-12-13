<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHits;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;

/**
 * The search engine of the content index (setting `contentIndex.engine`): `none` ({@see DriveNoContentIndex}) and
 * `qdrant` ({@see DriveQdrantContentIndex}). One instance serves exactly one tenant's collection: every write carries
 * the tenant in each point's payload and every read and delete is filtered by it, whatever the caller passed (plan 14
 * › Tenant isolation). A failure throws {@see DriveContentIndexUnavailableException}.
 */
interface DriveContentIndex
{
    /** Whether the tenant's collection exists and answers */
    public function isAvailable(): bool;

    /** Creates the tenant's collection with its vectors and payload indexes (operator command only); idempotent */
    public function provisionCollection(int $dimensions): void;

    /** Drops the tenant's collection (operator command only) */
    public function dropCollection(): void;

    public function upsertPoints(DriveIndexPoints $driveIndexPoints): void;

    /** Deletes the points of a node that are not among `$keptPointIds` (all of them for an empty list) */
    public function deletePointsOfNode(int $driveNodeId, array $keptPointIds = []): void;

    /** Deletes the points of every file below a folder */
    public function deletePointsBelowFolder(int $folderNodeId): void;

    public function deletePointsOfSpace(int $driveSpaceId): void;

    /** How many points a node has (the reconcile run and the tests) */
    public function countPointsOfNode(int $driveNodeId): int;

    /** The best hits (one per node) of a query in the tenant's collection, words and meaning fused by rank */
    public function query(DriveIndexQuery $driveIndexQuery): DriveIndexHits;

    /**
     * Further passages (CONTENT points) of the given nodes for a query, best first, at most `$perNode` per node and
     * none of `$excludedPointIds` (the passages a page already shows): the `furtherMatches` of a search's hits. Ranked
     * by the query's words when it has any, else by its meaning; the query's filters other than spaces do not apply
     * (the nodes were accepted already).
     *
     * @param int[] $driveNodeIds
     * @param string[] $excludedPointIds
     */
    public function findFurtherPassagesOfNodes(DriveIndexQuery $driveIndexQuery, array $driveNodeIds, int $perNode, array $excludedPointIds = []): DriveIndexHits;

    /**
     * How many of the given words each node holds (one sparse query per word under the query's filters, at most
     * `$candidateLimit` points per word): node id => number of words found in its points (name, path, description,
     * tags, text). For the word coverage of a search's rank classes and quality cut; nodes without any word are absent.
     *
     * @param int[] $termIds term ids of {@see DriveSparseTextEncoder::findTermId()}
     * @return int[] word counts keyed by node id
     */
    public function findTermCountsOfNodes(DriveIndexQuery $driveIndexQuery, array $termIds, int $candidateLimit): array;

    /**
     * The points of the tenant without a dense vector (meaning), of one kind (`FACTS`, `CONTENT`) or all kinds: their
     * count, for `app:drive:index:fill-missing-vectors`
     */
    public function countPointsWithoutDenseVector(?string $kind = null): int;

    /**
     * The files that have a point without a dense vector, at most `$limit` (a repair run writes an index task for each)
     *
     * @return int[] the space id of each such file, keyed by its node id
     */
    public function findSpaceIdsOfNodesWithoutDenseVector(int $limit): array;

    /** The tenant this instance serves */
    public function getTenantId(): string;
}

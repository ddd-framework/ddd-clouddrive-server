<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHits;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The engine `none`: no content index; never available, writes nothing, finds nothing.
 */
#[Exclude]
class DriveNoContentIndex implements DriveContentIndex
{
    public function __construct(protected string $tenantId = '')
    {
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function provisionCollection(int $dimensions): void
    {
        throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_NOT_CONFIGURED, 'contentIndex.engine is none');
    }

    public function dropCollection(): void
    {
    }

    public function upsertPoints(DriveIndexPoints $driveIndexPoints): void
    {
    }

    public function deletePointsOfNode(int $driveNodeId, array $keptPointIds = []): void
    {
    }

    public function deletePointsBelowFolder(int $folderNodeId): void
    {
    }

    public function deletePointsOfSpace(int $driveSpaceId): void
    {
    }

    public function countPointsOfNode(int $driveNodeId): int
    {
        return 0;
    }

    public function query(DriveIndexQuery $driveIndexQuery): DriveIndexHits
    {
        return new DriveIndexHits();
    }

    public function findFurtherPassagesOfNodes(DriveIndexQuery $driveIndexQuery, array $driveNodeIds, int $perNode, array $excludedPointIds = []): DriveIndexHits
    {
        return new DriveIndexHits();
    }

    public function findTermCountsOfNodes(DriveIndexQuery $driveIndexQuery, array $termIds, int $candidateLimit): array
    {
        return [];
    }

    public function countPointsWithoutDenseVector(?string $kind = null): int
    {
        return 0;
    }

    public function findSpaceIdsOfNodesWithoutDenseVector(int $limit): array
    {
        return [];
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }
}

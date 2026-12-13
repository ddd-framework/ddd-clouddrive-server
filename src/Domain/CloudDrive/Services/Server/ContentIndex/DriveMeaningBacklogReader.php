<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

/**
 * An engine that tells which files still wait for meaning vectors of their passages ({@see DriveQdrantContentIndex}):
 * a search answers `isMeaningPending` per hit and `meaningPendingFileCount`, so a backlog does not look like bad
 * ranking. Optional beside {@see DriveContentIndex}: without it the answer leaves both unknown (null).
 */
interface DriveMeaningBacklogReader
{
    /**
     * The files among `$driveNodeIds` (of the instance's tenant) with a passage that has no meaning vector yet (a
     * passage left without one on purpose, past `chunk.maxDensePerFile`, does not count). Throws
     * {@see DriveContentIndexUnavailableException} when the engine fails.
     *
     * @param int[] $driveNodeIds
     * @return int[]
     */
    public function findNodeIdsWithOwedMeaningVectors(array $driveNodeIds): array;
}

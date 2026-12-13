<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;

/**
 * An engine that answers stored points with their dense vector ({@see DriveQdrantContentIndex}): the index job reuses
 * the vector of a point whose embedded text did not change ({@see \DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload::$denseInputSha256})
 * and learns which blob a file was indexed from. Optional beside {@see DriveContentIndex}: an engine without it simply
 * embeds again.
 */
interface DriveIndexPointReader
{
    /**
     * The stored points among `$pointIds` of the instance's tenant (payload and dense vector, no sparse vector); an
     * id that is not stored is absent. Throws {@see DriveContentIndexUnavailableException} when the engine fails.
     *
     * @param string[] $pointIds
     */
    public function findPointsWithDenseVector(array $pointIds): DriveIndexPoints;
}

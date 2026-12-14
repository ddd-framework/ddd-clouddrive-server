<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

/**
 * An engine that tells a missing collection from one that does not answer ({@see DriveQdrantContentIndex}): the
 * maintenance provisions a missing collection itself and leaves an existing one as it is
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::provisionMissingCollection()}),
 * `app:drive:index:status` names what to do. Optional beside {@see DriveContentIndex}: an engine without it is never
 * provisioned by the maintenance.
 */
interface DriveCollectionInspector
{
    /**
     * The size of the dense vector of the instance's collection: null when the engine answers that the collection does
     * not exist, 0 for a collection without a dense vector. Throws {@see DriveContentIndexUnavailableException} when the
     * engine does not answer or answers with an error.
     */
    public function findCollectionDenseDimensions(): ?int;
}

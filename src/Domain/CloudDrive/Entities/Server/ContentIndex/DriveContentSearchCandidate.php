<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A hit of a content search before its page is cut: the hit, the index hit that found it (null for a name hit) and the
 * share of the query's content words it holds (0..1). The quality cut and the ranking work on these.
 */
class DriveContentSearchCandidate extends ValueObject
{
    public DriveContentSearchHit $hit;

    /** The index point that found it; null for a hit by its name only */
    public ?DriveIndexHit $indexHit = null;

    /** The share of the query's content words the file holds, 0..1 */
    public float $wordCoverage = 0.0;

    public static function create(DriveContentSearchHit $driveContentSearchHit, ?DriveIndexHit $driveIndexHit, float $wordCoverage): static
    {
        $driveContentSearchCandidate = new static();
        $driveContentSearchCandidate->hit = $driveContentSearchHit;
        $driveContentSearchCandidate->indexHit = $driveIndexHit;
        $driveContentSearchCandidate->wordCoverage = $wordCoverage;
        return $driveContentSearchCandidate;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->hit->driveNodeId);
    }
}

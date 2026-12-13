<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The candidates of one content search (one per node), in the order they were added or sorted.
 *
 * @property DriveContentSearchCandidate[] $elements
 * @method DriveContentSearchCandidate[] getElements()
 * @method DriveContentSearchCandidate|null getByUniqueKey(string $uniqueKey)
 */
class DriveContentSearchCandidates extends ObjectSet
{
    /** @param DriveContentSearchCandidate[] $driveContentSearchCandidates */
    public static function fromCandidates(array $driveContentSearchCandidates): static
    {
        $candidates = new static();
        foreach ($driveContentSearchCandidates as $driveContentSearchCandidate) {
            $candidates->add($driveContentSearchCandidate);
        }
        return $candidates;
    }
}

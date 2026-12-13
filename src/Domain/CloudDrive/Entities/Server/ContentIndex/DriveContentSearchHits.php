<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The hits of a content search in their fused order.
 *
 * @property DriveContentSearchHit[] $elements
 * @method DriveContentSearchHit[] getElements()
 * @method DriveContentSearchHit|null getByUniqueKey(string $uniqueKey)
 */
class DriveContentSearchHits extends ObjectSet
{
    public function findHitOfNode(int $driveNodeId): ?DriveContentSearchHit
    {
        return $this->getByUniqueKey(DriveContentSearchHit::uniqueKeyStatic((string)$driveNodeId));
    }
}

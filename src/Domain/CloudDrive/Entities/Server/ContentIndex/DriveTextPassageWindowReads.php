<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The passage windows a page of search hits reads, one per hit by node id
 *
 * @property DriveTextPassageWindowRead[] $elements
 * @method DriveTextPassageWindowRead[] getElements()
 * @method DriveTextPassageWindowRead|null getByUniqueKey(string $uniqueKey)
 */
class DriveTextPassageWindowReads extends ObjectSet
{
    public function findReadOfNode(int $driveNodeId): ?DriveTextPassageWindowRead
    {
        return $this->getByUniqueKey(DriveTextPassageWindowRead::uniqueKeyStatic((string)$driveNodeId));
    }
}

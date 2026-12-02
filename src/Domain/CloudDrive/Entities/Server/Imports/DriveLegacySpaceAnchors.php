<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The anchors of a 0.9 export, one per space at most
 *
 * @property DriveLegacySpaceAnchor[] $elements
 * @method DriveLegacySpaceAnchor[] getElements()
 * @method DriveLegacySpaceAnchor|null getByUniqueKey(string $uniqueKey)
 */
class DriveLegacySpaceAnchors extends ObjectSet
{
    public function findAnchorOfSpace(int $driveSpaceId): ?DriveLegacySpaceAnchor
    {
        return $this->getByUniqueKey(DriveLegacySpaceAnchor::uniqueKeyStatic((string)$driveSpaceId));
    }
}

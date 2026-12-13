<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Hits in rank order.
 *
 * @property DriveIndexHit[] $elements
 * @method DriveIndexHit[] getElements()
 */
class DriveIndexHits extends ObjectSet
{
}

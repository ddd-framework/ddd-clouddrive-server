<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Day windows in order (the fixed periods of a search's facets)
 *
 * @property DriveSearchDayWindow[] $elements
 * @method DriveSearchDayWindow[] getElements()
 * @method DriveSearchDayWindow|null getByUniqueKey(string $uniqueKey)
 */
class DriveSearchDayWindows extends ObjectSet
{
}

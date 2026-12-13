<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The depth rules in their order: the first that matches a place decides.
 *
 * @property DriveIndexDepthRule[] $elements
 * @method DriveIndexDepthRule[] getElements()
 */
class DriveIndexDepthRules extends ObjectSet
{
}

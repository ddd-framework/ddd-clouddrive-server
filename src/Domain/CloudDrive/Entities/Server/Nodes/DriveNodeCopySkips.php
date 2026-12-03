<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The nodes inside copied folders that were left out. Pending client change: the client's `DriveNodeCopySkips`.
 *
 * @property DriveNodeCopySkip[] $elements
 * @method DriveNodeCopySkip[] getElements()
 */
class DriveNodeCopySkips extends ObjectSet
{
}

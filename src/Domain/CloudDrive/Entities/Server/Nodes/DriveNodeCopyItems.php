<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * One result per node a copy was asked for. Pending client change: the client's `DriveNodeCopyItems`.
 *
 * @property DriveNodeCopyItem[] $elements
 * @method DriveNodeCopyItem[] getElements()
 */
class DriveNodeCopyItems extends ObjectSet
{
}

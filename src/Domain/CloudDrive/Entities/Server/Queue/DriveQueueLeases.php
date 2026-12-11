<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveQueueLease[] $elements
 * @method DriveQueueLease[] getElements()
 * @method DriveQueueLease|null first()
 */
class DriveQueueLeases extends ObjectSet
{
}

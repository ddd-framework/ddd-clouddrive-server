<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveQueueControlEvent[] $elements
 * @method DriveQueueControlEvent[] getElements()
 * @method DriveQueueControlEvent|null first()
 */
class DriveQueueControlEvents extends ObjectSet
{
}

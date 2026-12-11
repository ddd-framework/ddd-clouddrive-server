<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * A message of the drive's job queue. It travels as its flat schema only (no PHP serialization, no DDD hydration;
 * `DriveQueueJsonCodec`), signed with the queue key (`DriveQueueSerializer`; docs/operations.md › Job queue). Every
 * message class routed to a drive transport implements it and is listed in
 * {@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec::MESSAGE_CLASSES}.
 */
interface DriveQueueMessageInterface
{
    /** The fields the codec writes and reads for this class, nothing else */
    public static function getQueueSchema(): DriveQueueSchema;
}

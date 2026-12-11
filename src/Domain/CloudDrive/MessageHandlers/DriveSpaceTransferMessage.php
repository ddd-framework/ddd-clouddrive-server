<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * Step 1 of an asynchronous transfer (docs/api.md H2, `asyncTransfer`): the rights were checked at enqueue; the job writes
 * the target and locks the source, then the feed carries `TRANSFER_PREPARED`. Transport `drive_transfer`.
 */
class DriveSpaceTransferMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveSpaceTransferHandler::class;

    public ?int $driveTransferId = null;

    public function __construct(?int $driveTransferId = null)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveTransferId = $driveTransferId;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(static::class, DriveQueueField::int('driveTransferId', true));
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * One task of the content index ({@see \DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask}) to bring
 * the index in line with PostgreSQL. Transport `drive_index`; its consumers reach the search service and the embedder.
 */
class DriveIndexTaskMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveIndexTaskHandler::class;

    public ?int $driveIndexTaskId = null;

    public function __construct(?int $driveIndexTaskId = null)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveIndexTaskId = $driveIndexTaskId;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(static::class, DriveQueueField::int('driveIndexTaskId', true));
    }
}

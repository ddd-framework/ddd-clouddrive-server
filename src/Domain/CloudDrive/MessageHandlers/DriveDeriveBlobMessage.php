<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * The derivatives of one blob (the WebP pictures of a released picture,
 * {@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService::deriveBlob()}), made in a consumer of the
 * transport `drive_render` (the worker that already decodes foreign files, with its scratch directory). Sent after a
 * release and by the maintenance (lost jobs, backfill).
 */
class DriveDeriveBlobMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveDeriveBlobHandler::class;

    /** @var int|null The blob whose derivatives are made */
    public ?int $driveBlobId = null;

    public function __construct(?int $driveBlobId = null)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveBlobId = $driveBlobId;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(
            static::class,
            DriveQueueField::int('driveBlobId', false)
        );
    }
}

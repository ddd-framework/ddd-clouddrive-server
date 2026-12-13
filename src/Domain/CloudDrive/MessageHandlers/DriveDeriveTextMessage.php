<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * The `TEXT` of one released blob for the content index
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService::deriveTextOfBlob()}). Transport
 * `drive_derive`; its consumers parse foreign bytes and reach only the database and the bucket (no network beyond).
 */
class DriveDeriveTextMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveDeriveTextHandler::class;

    public ?int $driveBlobId = null;

    /** @var string|null The name of a file holding the blob: its extension helps tell the format */
    public ?string $fileName = null;

    public function __construct(?int $driveBlobId = null, ?string $fileName = null)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveBlobId = $driveBlobId;
        $this->fileName = $fileName;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(
            static::class,
            DriveQueueField::int('driveBlobId', true),
            DriveQueueField::string('fileName', DriveQueueSchema::NAME_MAX_LENGTH, true)
        );
    }
}

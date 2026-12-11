<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * The conversion of one version's Office content to its PDF rendition in a worker
 * ({@see \DDD\Domain\CloudDrive\Services\DriveOfficeRenditionsService}, setting `CloudDrive.Server.settings.officeRenditions`).
 * The host routes it to the transport `drive_render` and gives that transport a consumer whose image holds LibreOffice
 * and fonts. A web request dispatches it only while it is routed to a transport a worker consumes
 * ({@see \DDD\Domain\CloudDrive\Services\DriveOfficeRenditionsService::isRenditionMessageRoutedToWorker()}); routed
 * nowhere, only a console command handles it in-process.
 */
class DriveOfficeRenditionMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveOfficeRenditionHandler::class;

    /** @var int|null The version whose content is converted (the rendition is stored per content, not per version) */
    public ?int $driveFileVersionId = null;

    public function __construct(?int $driveFileVersionId = null)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveFileVersionId = $driveFileVersionId;
    }

    /** @var int|null Instead of a version: a released blob that belongs to no version (the stored bytes of an external drive's file) */
    public ?int $driveBlobId = null;

    /** @var string|null The name of that blob's file: its extension tells the format */
    public ?string $fileName = null;

    /** The conversion of a blob that belongs to no version ({@see \DDD\Domain\CloudDrive\Services\DriveOfficeRenditionsService::renderRenditionOfBlob()}) */
    public static function forBlob(int $driveBlobId, string $fileName): static
    {
        $message = new static();
        $message->driveBlobId = $driveBlobId;
        $message->fileName = $fileName;
        return $message;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(
            static::class,
            DriveQueueField::int('driveFileVersionId', true),
            DriveQueueField::int('driveBlobId', true),
            DriveQueueField::string('fileName', DriveQueueSchema::PATH_MAX_LENGTH, true)
        );
    }
}

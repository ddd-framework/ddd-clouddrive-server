<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;

/**
 * Multi-tenant K11 (docs/api.md): the scan and the type policy of a completed blob without a version (an EXTERNAL
 * space's blob) as a job of the tenant's ingest queue; a scan never runs in a web process (§3.3.17). Transport
 * `drive_ingest`; the audience of the enqueuing call picks the type policy.
 */
class DriveIngestBlobMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveIngestBlobHandler::class;

    public ?int $driveBlobId = null;

    public ?string $fileName = null;

    /**
     * The dispatch this message belongs to (the blob's `ingestDispatchedAt`, `Y-m-d H:i:s`): its completion marks only
     * that dispatch handled ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::markIngestHandled()}).
     * No field of the queue schema: it travels as a
     * {@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestDispatchStamp}, which a consumer of an
     * earlier release drops; null in a job of an earlier release (its completion stamps as before)
     */
    public ?string $ingestDispatchedAt = null;

    /**
     * false: K11 asked for a release without the malware scan (an EXTERNAL space's blob only). No field of the queue
     * schema: it travels as a {@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestWithoutScanStamp}, which a
     * consumer of an earlier release drops (it scans); true in a job of an earlier release
     */
    public bool $isScanned = true;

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

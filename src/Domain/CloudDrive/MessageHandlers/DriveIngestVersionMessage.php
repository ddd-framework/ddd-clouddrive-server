<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSchema;
use DDD\Infrastructure\Libs\Config;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The ingest of one new version in a worker (setting `CloudDrive.Server.settings.asyncIngest`): SHA-256, malware scan, dedup,
 * release. The host routes it to the transport `drive_ingest` and gives that transport a consumer.
 *
 * Bulk ingests (`$isBulk`: the maintenance's rescans and lost ingests, many files a download job writes) go to the
 * transport `drive_ingest_bulk` ({@see DriveIngestVersionHandler::BULK_TRANSPORT}) when the setting
 * `CloudDrive.Server.settings.bulkIngestTransport` is true: the host defines that transport and gives it its own consumer, so
 * a person's upload never waits behind them. Off (the default), every ingest takes the routing of the message class.
 */
class DriveIngestVersionMessage extends AppMessage implements DriveQueueMessageInterface
{
    use DriveJobContextTrait;

    public static string $messageHandler = DriveIngestVersionHandler::class;

    public ?int $driveFileVersionId = null;

    public bool $isScanned = true;

    public ?string $workingCopyKey = null;

    /** @var bool true = an ingest nobody waits for (maintenance, bulk writes): the bulk transport when one is set */
    public bool $isBulk = false;

    /**
     * The dispatch this message belongs to (the blob's `ingestDispatchedAt`, `Y-m-d H:i:s`): its completion marks only
     * that dispatch handled ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::markIngestHandled()}).
     * No field of the queue schema: it travels as a
     * {@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestDispatchStamp}, which a consumer of an
     * earlier release drops; null in a job of an earlier release (its completion stamps as before)
     */
    public ?string $ingestDispatchedAt = null;

    public function __construct(?int $driveFileVersionId = null, bool $isScanned = true, ?string $workingCopyKey = null, bool $isBulk = false)
    {
        parent::__construct();
        $this->captureCallContext();
        $this->driveFileVersionId = $driveFileVersionId;
        $this->isScanned = $isScanned;
        $this->workingCopyKey = $workingCopyKey;
        $this->isBulk = $isBulk;
    }

    /**
     * A bulk ingest goes to `drive_ingest_bulk` when `bulkIngestTransport` is on (a TransportNamesStamp beside the
     * caller's stamps); any other to the message's routing.
     */
    public function dispatch(array $stamps = []): void
    {
        parent::dispatch($this->buildDispatchStamps($stamps));
    }

    /**
     * @param StampInterface[] $stamps the caller's stamps
     * @return StampInterface[] the caller's stamps, for a bulk ingest with the bulk transport's TransportNamesStamp
     */
    public function buildDispatchStamps(array $stamps = []): array
    {
        $bulkTransportName = static::findBulkTransportName();
        if ($this->isBulk && $bulkTransportName !== null) {
            $stamps[] = new TransportNamesStamp([$bulkTransportName]);
        }
        return $stamps;
    }

    /** The transport of bulk ingests when `CloudDrive.Server.settings.bulkIngestTransport` is on; null = the message's routing */
    public static function findBulkTransportName(): ?string
    {
        return DriveServerSettings::get('settings.bulkIngestTransport') === true ? DriveIngestVersionHandler::BULK_TRANSPORT : null;
    }

    public static function getQueueSchema(): DriveQueueSchema
    {
        return DriveQueueSchema::forDriveJob(
            static::class,
            DriveQueueField::int('driveFileVersionId', true),
            DriveQueueField::bool('isScanned'),
            DriveQueueField::string('workingCopyKey', DriveQueueSchema::NAME_MAX_LENGTH, true),
            DriveQueueField::bool('isBulk')
        );
    }
}

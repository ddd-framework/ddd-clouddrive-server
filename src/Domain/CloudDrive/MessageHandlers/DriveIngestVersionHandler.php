<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Runs the ingest of one version ({@see DriveVersionsService::ingestVersion()}); a lost run is redone by
 * `app:drive:maintain`. The ingest is a system job: it runs without rights restrictions, so a message without an
 * account (dispatched by a command, a migration, an agent run without a person) is ingested like any other. A version
 * that does not exist (any more) is logged, never dropped silently.
 *
 * It takes the messages of both ingest transports: `drive_ingest` (a person's writes) and `drive_ingest_bulk` (bulk
 * ingests, setting `bulkIngestTransport`, {@see DriveIngestVersionMessage::$isBulk}), each with its own consumer.
 */
#[AsMessageHandler(fromTransport: DriveIngestVersionHandler::TRANSPORT)]
#[AsMessageHandler(fromTransport: DriveIngestVersionHandler::BULK_TRANSPORT)]
class DriveIngestVersionHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'drive_ingest';

    /** @var string the transport of bulk ingests (maintenance, many files of a download job) */
    public const string BULK_TRANSPORT = 'drive_ingest_bulk';

    /** Stamps `ingestHandledAt` of the blob the message was for; a failing stamp is logged, never thrown */
    protected function markBlobHandled(int $driveBlobId, ?string $ingestDispatchedAt = null): void
    {
        try {
            /** @var DriveBlobsService $driveBlobsService */
            $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
            $driveBlobsService->markIngestHandled($driveBlobId, $ingestDispatchedAt);
        } catch (Throwable $throwable) {
            $this->logShortException($this->getLogger(), "Ingest of drive blob {$driveBlobId}: handled stamp", $throwable);
        }
    }

    public function __invoke(DriveIngestVersionMessage $message): void
    {
        set_time_limit(300);
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        $this->getLogger()->info("Ingest of drive version {$message->driveFileVersionId}");
        DDDService::instance()->deactivateEntityRightsRestrictions();
        $driveBlobId = null;
        try {
            /** @var DriveVersionsService $driveVersionsService */
            $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
            $driveFileVersion = $driveVersionsService->find((int)$message->driveFileVersionId, false);
            if (!$driveFileVersion instanceof DriveFileVersion) {
                $this->getLogger()->warning("Ingest of drive version {$message->driveFileVersionId} skipped: the version does not exist");
                return;
            }
            $driveBlobId = (int)$driveFileVersion->driveBlobId;
            $message->runWithJobClaims('ingest', $driveVersionsService->ingestVersion(...), $driveFileVersion, $message->isScanned, $message->workingCopyKey, false);
        } catch (Throwable $throwable) {
            $this->logShortException($this->getLogger(), "Ingest of drive version {$message->driveFileVersionId}", $throwable);
        } finally {
            // handled, also after a failure: the maintenance may send the blob again (DriveBlob::hasPendingIngestMessage())
            if ($driveBlobId !== null && $driveBlobId > 0) {
                $this->markBlobHandled($driveBlobId, $message->ingestDispatchedAt);
            }
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }
}

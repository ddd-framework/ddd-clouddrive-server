<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Runs {@see DriveIngestBlobMessage}: the scan and type policy of a blob without a version, in an ingest consumer.
 * A job that fails on the way (a read cut short, a scratch write, a store or database hiccup) never leaves the blob
 * PENDING without a job: it becomes SCAN_FAILED ({@see DriveBlobsService::markIngestFailedForRetry()}), sent again by
 * the failed-scan maintenance or the next K11 call, and the job counts as handled. When that cannot be written either,
 * the failure is thrown: no handled stamp, Messenger retries the job.
 */
#[AsMessageHandler(fromTransport: DriveIngestVersionHandler::TRANSPORT)]
class DriveIngestBlobHandler extends AppMessageHandler
{
    public function __invoke(DriveIngestBlobMessage $message): void
    {
        set_time_limit(300);
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        $this->getLogger()->info("Ingest of drive blob {$message->driveBlobId}");
        DDDService::instance()->deactivateEntityRightsRestrictions();
        $driveBlobsService = $this->getDriveBlobsService();
        try {
            try {
                $message->runWithJobClaims('ingest', $driveBlobsService->ingestCompletedBlobOfJobWithScanChoice(...), (int)$message->driveBlobId, $message->fileName, $message->audience, $message->isScanned);
            } catch (Throwable $throwable) {
                $this->logShortException($this->getLogger(), "Ingest of drive blob {$message->driveBlobId}", $throwable);
                try {
                    $driveBlobsService->markIngestFailedForRetry((int)$message->driveBlobId, 'the ingest job failed (' . $throwable::class . ')');
                } catch (Throwable $markFailure) {
                    $this->logShortException($this->getLogger(), "Ingest of drive blob {$message->driveBlobId}: the retry state", $markFailure);
                    // nothing recorded: the job itself is retried (no handled stamp, the message stays pending)
                    throw $throwable;
                }
            }
            try {
                $driveBlobsService->markIngestHandled((int)$message->driveBlobId, $message->ingestDispatchedAt);
            } catch (Throwable $throwable) {
                $this->logShortException($this->getLogger(), "Ingest of drive blob {$message->driveBlobId}: handled stamp", $throwable);
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}

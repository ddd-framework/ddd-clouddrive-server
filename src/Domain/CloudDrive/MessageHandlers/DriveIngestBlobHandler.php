<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/** Runs {@see DriveIngestBlobMessage}: the scan and type policy of a blob without a version, in an ingest consumer */
#[AsMessageHandler(fromTransport: DriveIngestVersionHandler::TRANSPORT)]
class DriveIngestBlobHandler extends AppMessageHandler
{
    public function __invoke(DriveIngestBlobMessage $message): void
    {
        set_time_limit(300);
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        $this->getLogger()->info("Ingest of drive blob {$message->driveBlobId}");
        DDDService::instance()->deactivateEntityRightsRestrictions();
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        try {
            $message->runWithJobClaims('ingest', $driveBlobsService->ingestCompletedBlobOfJob(...), (int)$message->driveBlobId, $message->fileName, $message->audience);
        } catch (Throwable $throwable) {
            $this->logShortException($this->getLogger(), "Ingest of drive blob {$message->driveBlobId}", $throwable);
        } finally {
            try {
                $driveBlobsService->markIngestHandled((int)$message->driveBlobId);
            } catch (Throwable $throwable) {
                $this->logShortException($this->getLogger(), "Ingest of drive blob {$message->driveBlobId}: handled stamp", $throwable);
            }
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }
}

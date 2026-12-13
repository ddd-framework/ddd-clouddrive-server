<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Makes the derivatives of one blob ({@see DriveBlobDerivativesService::deriveBlob()}) in a consumer of `drive_render`.
 * A system job: no rights restrictions (the reader's rights are checked when a derivative is fetched). A failure of the
 * environment is logged and leaves the derivatives PENDING: the maintenance sends them again.
 */
#[AsMessageHandler(fromTransport: DriveDeriveBlobHandler::TRANSPORT)]
class DriveDeriveBlobHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'drive_render';

    public function __invoke(DriveDeriveBlobMessage $message): void
    {
        set_time_limit(180);
        DDDService::instance()->raiseMemoryLimitToAtLeast('768M');
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            $message->runWithJobClaims('derive', $driveBlobDerivativesService->deriveBlob(...), (int)$message->driveBlobId);
        } catch (Throwable $throwable) {
            $this->logShortException($this->getLogger(), "Derivatives of drive blob {$message->driveBlobId}", $throwable);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }
}

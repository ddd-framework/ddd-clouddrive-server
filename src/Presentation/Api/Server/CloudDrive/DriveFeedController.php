<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveFeedCursor;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFeedGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFeedGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Route;

/** J. The change feed of every space (docs/api.md J1, 3.3, 3.4) */
#[Route('/api/drive')]
class DriveFeedController extends DriveServiceController
{
    /**
     * J1 (SYSTEM): events after `(txid, id)`, only of transactions below the oldest one still running; at most 5000.
     * Accesses are never in it; the host's consumer acts on PURGED, SPACE_ERASED and TRANSFER_PREPARED. Every page names
     * the database's `epoch`; a cursor of another epoch or beyond the newest transaction answers 409
     * `CURSOR_FROM_OTHER_EPOCH` (3.4).
     */
    #[Get('/changes')]
    #[Summary('DriveChangeEvents Feed')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveFeed(DriveFeedGetRequestDto $requestDto, DriveChangesService $driveChangesService, DriveRestoreGenerationsService $driveRestoreGenerationsService): DriveFeedGetResponseDto
    {
        $afterCursor = DriveFeedCursor::fromString($requestDto->after);
        $driveRestoreGenerationsService->requireCursorOfCurrentEpoch($afterCursor, $requestDto->epoch);
        $driveChangeEvents = $driveChangesService->findFeedPage($afterCursor, max(1, min(DriveChangesService::MAX_CHANGES_PER_PAGE, $requestDto->limit ?? 1000)));
        $responseDto = new DriveFeedGetResponseDto();
        $responseDto->driveChangeEvents = $driveChangeEvents;
        $responseDto->epoch = $driveRestoreGenerationsService->getCurrentEpoch();
        $lastEvent = null;
        foreach ($driveChangeEvents->getElements() as $driveChangeEvent) {
            $lastEvent = $driveChangeEvent;
        }
        $responseDto->nextCursor = $lastEvent !== null
            ? DriveFeedCursor::fromEvent((string)$lastEvent->txid, (int)$lastEvent->id)->toString()
            : $afterCursor?->toString();
        return $responseDto;
    }
}

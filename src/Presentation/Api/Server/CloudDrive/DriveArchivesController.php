<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveArchiveCreateRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveArchiveRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveArchiveResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobArchiveCreateRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveContentDeliveryResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/**
 * E5, E6, K18: ZIP downloads of several files and folders (docs/api.md). Preparing resolves and checks the selection
 * once and stores it as an archive; E6 answers a 60-second byte path (`/drive-content/archives?token=`, E7) the host
 * streams or hands to its nginx, like a single file's delivery.
 */
#[Route('/api/drive')]
class DriveArchivesController extends DriveServiceController
{
    /** E5: an archive of files and folders of a space (READ; folders with their subtree; unreleased files left out) */
    #[Post('/spaces/{driveSpaceId}/archives')]
    #[Summary('DriveArchive Create')]
    #[DriveRoute(mutating: true)]
    public function createDriveArchive(DriveArchiveCreateRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveArchivesService $driveArchivesService): DriveArchiveResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        return DriveArchiveResponseDto::ofSummary($driveArchivesService->prepareNodeArchive($driveSpace, $requestDto->driveNodeIds, $requestDto->fileName, $includeSystem));
    }

    /** E6: the byte path of a prepared archive, for the principal and host that prepared it (60 s) */
    #[Post('/archives/{driveArchiveId}/deliveries')]
    #[Summary('DriveArchive Delivery')]
    #[DriveRoute(mutating: true)]
    public function createDriveArchiveDelivery(DriveArchiveRequestDto $requestDto, DriveArchivesService $driveArchivesService): DriveContentDeliveryResponseDto
    {
        $driveArchiveToken = $driveArchivesService->createDelivery($requestDto->driveArchiveId);
        $responseDto = new DriveContentDeliveryResponseDto();
        $responseDto->url = (string)$driveArchiveToken->url;
        $responseDto->expiresAt = DateTime::fromTimestamp($driveArchiveToken->expiresAt);
        return $responseDto;
    }

    /** K18: an archive of released blobs of a space with the host's paths (a connected drive's selection) */
    #[Post('/system/spaces/{driveSpaceId}/archives')]
    #[Summary('DriveArchive System Create')]
    #[DriveRoute(mutating: true, systemOnly: true)]
    public function createDriveBlobArchive(DriveBlobArchiveCreateRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveArchivesService $driveArchivesService): DriveArchiveResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $skippedItems = new DriveArchiveSkippedItems();
        foreach ($requestDto->skippedItems?->getElements() ?? [] as $driveArchiveSkippedItem) {
            $skippedItems->add($driveArchiveSkippedItem);
        }
        return DriveArchiveResponseDto::ofSummary($driveArchivesService->prepareBlobArchive($driveSpace, $requestDto->entries, $skippedItems, $requestDto->fileName));
    }
}

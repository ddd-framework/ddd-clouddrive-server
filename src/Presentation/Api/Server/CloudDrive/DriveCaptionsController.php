<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobCaptionsService;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCaptionCandidatesGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCaptionCandidatesGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCaptionPutRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCaptionResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Put;
use DDD\Presentation\Base\Router\Routes\Route;

/** K19, K20: machine captions of pictures, written by the host's vision model (docs/api.md; SYSTEM only) */
#[Route('/api/drive')]
class DriveCaptionsController extends DriveServiceController
{
    public const int MAX_NODE_IDS = 500;

    /**
     * K19: pictures without description and (unless `includeCaptioned`) without caption whose TILE is READY, by node id
     * ascending; empty with the reason while captions are off
     */
    #[Get('/system/captions/candidates')]
    #[Summary('DriveCaption Candidates')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveCaptionCandidates(DriveCaptionCandidatesGetRequestDto $requestDto, DriveBlobCaptionsService $driveBlobCaptionsService): DriveCaptionCandidatesGetResponseDto
    {
        $limit = max(1, min(DriveCaptionSettings::fromConfig()->maxCandidatesPerPage, $requestDto->limit ?? 100));
        $driveNodeIds = array_slice(array_values(array_filter(array_map('intval', explode(',', (string)$requestDto->nodeIds)))), 0, self::MAX_NODE_IDS);
        $responseDto = new DriveCaptionCandidatesGetResponseDto();
        $responseDto->captionsOffReason = $driveBlobCaptionsService->findCaptionsOffReason();
        $responseDto->captionsEnabled = $responseDto->captionsOffReason === null;
        $responseDto->candidates = $driveBlobCaptionsService->findCaptionCandidates($limit, max(0, $requestDto->afterNodeId ?? 0), $driveNodeIds, (bool)$requestDto->includeCaptioned);
        $candidates = $responseDto->candidates->getElements();
        if (count($candidates) >= $limit) {
            $responseDto->nextAfterNodeId = end($candidates)->driveNodeId;
        }
        return $responseDto;
    }

    /**
     * K20: keeps a picture's caption (replacing the blob's caption) and queues the index of every file showing the blob;
     * 409 `CAPTION_BLOB_CHANGED` when the file shows another blob now, 409 `CAPTIONS_OFF` while captions are off
     */
    #[Put('/system/nodes/{driveNodeId}/caption')]
    #[Summary('DriveCaption Put')]
    #[DriveRoute(mutating: true, systemOnly: true)]
    public function putDriveCaption(DriveCaptionPutRequestDto $requestDto, DriveBlobCaptionsService $driveBlobCaptionsService): DriveCaptionResponseDto
    {
        $driveBlobCaption = DriveBlobCaption::sanitize(
            $requestDto->driveBlobId,
            $requestDto->text,
            $requestDto->keywords,
            $requestDto->visibleText,
            $requestDto->containsText,
            $requestDto->languageCode,
            $requestDto->model,
            $requestDto->inputKind
        );
        $responseDto = new DriveCaptionResponseDto();
        $responseDto->caption = $driveBlobCaptionsService->writeCaptionOfNode($requestDto->driveNodeId, $driveBlobCaption);
        return $responseDto;
    }
}

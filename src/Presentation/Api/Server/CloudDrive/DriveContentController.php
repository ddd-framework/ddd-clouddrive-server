<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveContentGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveContentGrantResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveContentDeliveryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveContentDeliveryResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/**
 * E. Content (docs/api.md E1-E3). E1 and E2 answer the grant's facts with an empty `url`: the client mints its own
 * content URL; fetching it, the host asks E3 for the service's byte URL under the reader's context.
 */
#[Route('/api/drive')]
class DriveContentController extends DriveServiceController
{
    /** E1: the facts of a file's released content for a purpose (404 not released) */
    #[Get('/nodes/{driveNodeId}/content')]
    #[Summary('DriveNode Content')]
    #[DriveRoute]
    public function getDriveNodeContent(DriveContentGetRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService, DriveContentGrantsService $driveContentGrantsService): DriveContentGrantResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $responseDto = new DriveContentGrantResponseDto();
        $responseDto->grant = $driveContentGrantsService->createContentGrant($driveNode, static::requirePurpose($requestDto->purpose), static::findVersionOfNode($driveNode, $requestDto->versionId, $driveVersionsService));
        return $responseDto;
    }

    /** E2: the PDF rendition of an Office file: READY, PENDING (the first call starts it) or FAILED (400 other files) */
    #[Get('/nodes/{driveNodeId}/rendition')]
    #[Summary('DriveNode Rendition')]
    #[DriveRoute]
    public function getDriveNodeRendition(DriveRenditionGetRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService, DriveOfficeRenditionsService $driveOfficeRenditionsService): DriveRenditionResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $driveOfficeRendition = $driveOfficeRenditionsService->requestRendition($driveNode, static::findVersionOfNode($driveNode, $requestDto->versionId, $driveVersionsService));
        $responseDto = new DriveRenditionResponseDto();
        $responseDto->state = $driveOfficeRendition->state;
        $responseDto->reason = $driveOfficeRendition->reason;
        $responseDto->grant = $driveOfficeRendition->grant;
        return $responseDto;
    }

    /**
     * E3: the host fetches the bytes for a reader: the checks of E1 under the current context, then a 60-second delivery
     * path of the service carrying the reader's principal and the calling host; the host streams it or hands it to its
     * nginx by `X-Accel-Redirect` (both with its credential), and asks again for every request
     */
    #[Post('/deliveries')]
    #[Summary('DriveContent Delivery')]
    #[DriveRoute]
    public function createDriveContentDelivery(DriveContentDeliveryRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService, DriveContentGrantsService $driveContentGrantsService): DriveContentDeliveryResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $driveContentGrant = $requestDto->derivative !== null && $requestDto->derivative !== ''
            ? $this->getDriveBlobDerivativesService()->createDerivativeDelivery(
                $driveNode,
                $requestDto->derivative,
                static::findVersionOfNode($driveNode, $requestDto->versionId, $driveVersionsService),
                $requestDto->cacheUntil
            )
            : $driveContentGrantsService->createDelivery(
            $driveNode,
            static::requirePurpose($requestDto->purpose),
            static::findVersionOfNode($driveNode, $requestDto->versionId, $driveVersionsService)
        );
        $responseDto = new DriveContentDeliveryResponseDto();
        $responseDto->url = (string)$driveContentGrant->url;
        $responseDto->expiresAt = $driveContentGrant->expiresAt ?? DateTime::fromTimestamp(time() + 60);
        return $responseDto;
    }

    /** The derivatives service, fetched here so that the action keeps its 3.4.0 signature (subclasses override it) */
    protected function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }

    /**
     * @throws BadRequestException
     */
    public static function requirePurpose(?string $purpose): string
    {
        $purpose = strtoupper(trim((string)($purpose ?? DriveContentGrant::PURPOSE_DOWNLOAD)));
        if (!in_array($purpose, DriveContentGrant::PEOPLE_PURPOSES, true)) {
            throw new BadRequestException(sprintf('purpose is one of %s.', implode(', ', DriveContentGrant::PEOPLE_PURPOSES)));
        }
        return $purpose;
    }

    /**
     * @throws NotFoundException
     */
    public static function findVersionOfNode(DriveNode $driveNode, ?int $versionId, DriveVersionsService $driveVersionsService): ?DriveFileVersion
    {
        if ($versionId === null) {
            return null;
        }
        $driveFileVersion = $driveVersionsService->find($versionId, false);
        // a version in the trash on its own has no content for anyone, like a trashed file
        if (!$driveFileVersion instanceof DriveFileVersion || (int)$driveFileVersion->driveNodeId !== (int)$driveNode->id || $driveFileVersion->isTrashed()) {
            throw new NotFoundException('Version not found.');
        }
        return $driveFileVersion;
    }
}

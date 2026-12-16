<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodes;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveTypePoliciesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReservationResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReserveRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobCopyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobDeliveryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobIngestRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobRenditionRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveContentDeliveryResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveNodesPurgeRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveNodesSystemQueryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Delete;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** K. System API, nodes and blobs (docs/api.md K6, K7, K9-K17; SYSTEM only, rights do not narrow) */
#[Route('/api/drive')]
class DriveSystemBlobsController extends DriveServiceController
{
    public const int MAX_EXPIRED_NODES = 1000;

    /** K6: nodes over all spaces whose expiry is before `expiresBefore`, oldest first (at most 1000) */
    #[Post('/system/nodes/query')]
    #[Summary('DriveNodes System Query')]
    #[DriveRoute(systemOnly: true)]
    public function queryExpiredDriveNodes(DriveNodesSystemQueryRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesGetResponseDto
    {
        $expiresBefore = DriveUploadsController::parseExpiry($requestDto->expiresBefore);
        if ($expiresBefore === null) {
            throw new BadRequestException('expiresBefore is a date-time (ISO 8601).');
        }
        $repoClass = new DBDriveNodes();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.expiresAt IS NOT NULL")
            ->andWhere("{$alias}.expiresAt < :expiresBefore")->setParameter('expiresBefore', $expiresBefore->format('Y-m-d H:i:s'))
            ->orderBy("{$alias}.expiresAt", 'ASC')->addOrderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, min(self::MAX_EXPIRED_NODES, $requestDto->limit ?? self::MAX_EXPIRED_NODES)));
        $driveNodes = $repoClass->find($queryBuilder, false);
        $responseDto = new DriveNodesGetResponseDto();
        $responseDto->driveNodes = $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
        $responseDto->items = new DriveNodeListItems();
        $nodesBySpaceId = [];
        foreach ($responseDto->driveNodes->getElements() as $driveNode) {
            $nodesBySpaceId[(int)$driveNode->driveSpaceId] ??= new DriveNodes();
            $nodesBySpaceId[(int)$driveNode->driveSpaceId]->add($driveNode);
        }
        foreach ($nodesBySpaceId as $driveSpaceId => $driveNodesOfSpace) {
            $driveSpace = $driveSpacesService->findSpaceWithRight((int)$driveSpaceId, \DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace::RIGHT_READ);
            if ($driveSpace instanceof DriveSpace) {
                foreach ($driveNodesService->buildListItems($driveNodesOfSpace, $driveSpace)->getElements() as $driveNodeListItem) {
                    $responseDto->items->add($driveNodeListItem);
                }
            }
        }
        return $responseDto;
    }

    /** K7: live or trashed nodes deleted for good, no trash (at most 200) */
    #[Post('/system/nodes/purge')]
    #[Summary('DriveNodes System Purge')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function purgeDriveNodesBySystem(DriveNodesPurgeRequestDto $requestDto, DriveMaintenanceService $driveMaintenanceService): DriveNodesBulkResponseDto
    {
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveMaintenanceService->purgeNodesBySystem($requestDto->driveNodeIds);
        return $responseDto;
    }

    /** K9: an upload into an EXTERNAL space (400 otherwise); upload token as F1 */
    #[Post('/system/spaces/{driveSpaceId}/blobs')]
    #[Summary('DriveBlob Reservation')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_UPLOAD)]
    public function reserveDriveBlob(DriveUploadReserveRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadReservationResponseDto
    {
        $driveSpace = static::requireExternalSpace($driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId));
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->reserveUpload($driveSpace, DriveUploadsController::buildUploadRequest($requestDto));
        return $responseDto;
    }

    /** K10: a blob's facts: state, reason code, size, hashes */
    #[Get('/system/blobs/{driveBlobId}')]
    #[Summary('DriveBlob Details')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveBlob(DriveBlobRequestDto $requestDto): DriveBlobGetResponseDto
    {
        return DriveServerResponses::buildBlobResponseOfId($requestDto->driveBlobId);
    }

    /**
     * K11: completes the upload, then scan and type policy of the space, inside the call (multi-tenant: queued).
     * `isScanned` false (an EXTERNAL space only): the type policy without the malware scan, released without a scan
     * record.
     */
    #[Post('/system/blobs/{driveBlobId}/ingest')]
    #[Summary('DriveBlob Ingest')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_BLOB)]
    public function ingestDriveBlob(DriveBlobIngestRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService, DriveTypePoliciesService $driveTypePoliciesService): DriveBlobGetResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        if (in_array($driveBlob->state, [DriveBlob::STATE_RELEASED, DriveBlob::STATE_BLOCKED], true)) {
            return DriveServerResponses::buildBlobResponse($driveBlob);
        }
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$driveBlob->driveSpaceId);
        $isScanned = $requestDto->isScanned !== false;
        if (!$isScanned) {
            // a release without the scan is the host's choice for a connected drive's file only, never for a space of ours
            static::requireExternalSpace($driveSpace);
        }
        $driveBlob = $driveBlobsService->completeUpload($driveBlob);
        $fileName = $requestDto->fileName !== null && trim($requestDto->fileName) !== '' ? trim($requestDto->fileName) : null;
        if (DriveTenantContextService::instance()->isMultiTenantMode()) {
            // multi-tenant: the scan runs in an ingest consumer of the tenant (§3.3.17), sent once while one waits.
            // With scanWaitSeconds the dispatch is committed first (the consumer sees the job only then), then the
            // call waits up to min(scanWaitSeconds, 10 s) for the job, holding its gateway slot (the tenant's web
            // share); the answer is the state reached (PENDING, or SCAN_FAILED while its scan is queued again)
            if (!in_array($driveBlob->state, [DriveBlob::STATE_PENDING, DriveBlob::STATE_SCAN_FAILED], true)) {
                return DriveServerResponses::buildBlobResponse($driveBlob);
            }
            $driveBlobsService->dispatchIngestOfBlobWithoutVersionWithScanChoice((int)$driveBlob->id, $fileName, $isScanned);
            $scanWaitSeconds = min(max(0, (int)$requestDto->scanWaitSeconds), DriveBlobsService::MAX_SCAN_WAIT_SECONDS);
            if ($scanWaitSeconds === 0) {
                return DriveServerResponses::buildBlobResponse($driveBlob);
            }
            /** @var DriveOperationsService $driveOperationsService */
            $driveOperationsService = DDDService::instance()->getService(DriveOperationsService::class);
            // the result is stored with the dispatch before the wait: a retry replays it
            $driveOperationsService->completeCurrentOperationAndCommit(200, ['driveBlobId' => (int)$driveBlob->id]);
            $waitedBlob = $driveBlobsService->waitForIngestOfBlob((int)$driveBlob->id, $scanWaitSeconds);
            return DriveServerResponses::buildBlobResponse($waitedBlob ?? $driveBlob);
        }
        $driveTypePolicy = $driveTypePoliciesService->buildTypePolicyForSpace($driveSpace, $driveSpacesService->getCurrentAudience());
        $ingestedBlob = $driveBlobsService->ingestBlob($driveBlob, $isScanned, $driveTypePolicy, $fileName);
        // the maintenance may have swept the blob as an abandoned PENDING one while it was ingested: then the answer
        // would name a row that is gone (held FOR SHARE until the call commits, so it cannot go after this check)
        $ingestedBlobState = $driveBlobsService->lockBlobForUse((int)$ingestedBlob->id);
        if ($ingestedBlobState === null || ($ingestedBlobState === DriveBlob::STATE_PURGING && $ingestedBlob->state !== DriveBlob::STATE_PURGING)) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::BLOB_PURGED, sprintf('Blob %d was purged while it was ingested: reserve the upload again.', (int)$ingestedBlob->id));
        }
        return DriveServerResponses::buildBlobResponse($ingestedBlob);
    }

    /** K12: the bytes of a RELEASED blob (Range) */
    #[Get('/system/blobs/{driveBlobId}/content')]
    #[Summary('DriveBlob Content')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveBlobContent(DriveBlobRequestDto $requestDto, Request $request, DriveBlobsService $driveBlobsService, DriveContentStreamsService $driveContentStreamsService): Response
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        if ($driveBlob->state !== DriveBlob::STATE_RELEASED) {
            throw new NotFoundException('The blob is not released.');
        }
        return $driveContentStreamsService->createBlobResponse($driveBlob, $request);
    }

    /** K13: a delivery URL for a blob of an EXTERNAL space the host checked at the provider */
    #[Post('/system/blobs/{driveBlobId}/deliveries')]
    #[Summary('DriveBlob Delivery')]
    #[DriveRoute(systemOnly: true)]
    public function createDriveBlobDelivery(DriveBlobDeliveryRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService, DriveContentGrantsService $driveContentGrantsService, DriveContentTokensService $driveContentTokensService): DriveContentDeliveryResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        static::requireExternalSpace($driveSpacesService->requireSpaceWithRight((int)$driveBlob->driveSpaceId));
        if ($driveBlob->state !== DriveBlob::STATE_RELEASED) {
            throw new NotFoundException('The blob is not released.');
        }
        $driveDeliveryToken = $driveContentGrantsService->buildDeliveryToken();
        $driveDeliveryToken->driveBlobId = (int)$driveBlob->id;
        $driveDeliveryToken->fileName = mb_substr(trim($requestDto->fileName), 0, 255);
        $driveDeliveryToken->contentType = $requestDto->contentType ?? $driveBlob->contentType;
        $driveDeliveryToken->isOfficeRendition = $requestDto->isOfficeRendition;
        $driveDeliveryToken->purpose = DriveContentController::requirePurpose($requestDto->purpose);
        // a connected drive's thumbnail: the preview lane's path, as for a drive file
        $driveDeliveryToken->isPreviewLane = $driveDeliveryToken->purpose === DriveContentGrant::PURPOSE_THUMBNAIL;
        $responseDto = new DriveContentDeliveryResponseDto();
        $responseDto->url = $driveContentTokensService->buildDeliveryUrl($driveContentTokensService->createDeliveryToken($driveDeliveryToken), $driveDeliveryToken->isPreviewLane);
        $responseDto->expiresAt = DateTime::fromTimestamp($driveDeliveryToken->expiresAt);
        return $responseDto;
    }

    /** K14: the PDF rendition of a blob; READY answers a delivery URL in `grant.url` */
    #[Post('/system/blobs/{driveBlobId}/rendition')]
    #[Summary('DriveBlob Rendition')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveBlobRendition(DriveBlobRenditionRequestDto $requestDto, DriveBlobsService $driveBlobsService, DriveOfficeRenditionsService $driveOfficeRenditionsService, DriveContentGrantsService $driveContentGrantsService, DriveContentTokensService $driveContentTokensService): DriveRenditionResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        $fileName = trim($requestDto->fileName);
        $driveOfficeRendition = $driveOfficeRenditionsService->requestRenditionOfBlob($driveBlob, $fileName);
        $responseDto = new DriveRenditionResponseDto();
        $responseDto->state = $driveOfficeRendition->state;
        $responseDto->reason = $driveOfficeRendition->reason;
        if ($driveOfficeRendition->state === DriveOfficeRendition::STATE_READY && $driveOfficeRenditionsService->findRenditionDeliveryOfBlob($driveBlob, $fileName) !== null) {
            $driveDeliveryToken = $driveContentGrantsService->buildDeliveryToken();
            $driveDeliveryToken->driveBlobId = (int)$driveBlob->id;
            $driveDeliveryToken->fileName = DriveOfficeRenditionsService::buildRenditionFileName($fileName);
            $driveDeliveryToken->contentType = DriveContentGrantsService::PDF_CONTENT_TYPE;
            $driveDeliveryToken->isOfficeRendition = true;
            $driveDeliveryToken->purpose = DriveContentGrant::PURPOSE_RENDITION;
            $driveContentGrant = new DriveContentGrant();
            $driveContentGrant->purpose = DriveContentGrant::PURPOSE_RENDITION;
            $driveContentGrant->url = $driveContentTokensService->buildDeliveryUrl($driveContentTokensService->createDeliveryToken($driveDeliveryToken));
            $driveContentGrant->expiresAt = DateTime::fromTimestamp($driveDeliveryToken->expiresAt);
            $responseDto->grant = $driveContentGrant;
        }
        return $responseDto;
    }

    /** K15: a blob of an EXTERNAL space copied into another space (quota reserved there); finished by F5 */
    #[Post('/system/blobs/{driveBlobId}/copies')]
    #[Summary('DriveBlob Copy')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_UPLOAD)]
    public function copyDriveBlob(DriveBlobCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadReservationResponseDto
    {
        $sourceBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        static::requireExternalSpace($driveSpacesService->requireSpaceWithRight((int)$sourceBlob->driveSpaceId));
        if ($sourceBlob->state !== DriveBlob::STATE_RELEASED) {
            throw new BadRequestException('Only a released blob can be copied.');
        }
        $targetSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId);
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->buildReservation($driveBlobsService->copyBlobIntoSpace($sourceBlob, $targetSpace));
        return $responseDto;
    }

    /**
     * K16: deletes a blob nothing references any more, with its object (409 while a version or a working-copy entry
     * uses it). The row is marked PURGING under its lock in the call's transaction; object and row go after the commit.
     */
    #[Delete('/system/blobs/{driveBlobId}')]
    #[Summary('DriveBlob Purge')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function purgeDriveBlob(DriveBlobRequestDto $requestDto, DriveBlobsService $driveBlobsService): DriveBlobGetResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        if (!$driveBlobsService->markForPurge($driveBlob)) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::BLOB_IN_USE, 'A version or a working copy still uses the blob: purge its node or discard the change first.');
        }
        $responseDto = DriveServerResponses::buildBlobResponse(clone $driveBlob);
        $driveBlobsService->purgeBlob($driveBlob);
        $responseDto->driveBlob->state = DriveBlob::STATE_PURGING;
        return $responseDto;
    }

    /** K17: the reservation again (fresh upload token) for an UPLOADING blob of an EXTERNAL space */
    #[Post('/system/blobs/{driveBlobId}/parts')]
    #[Summary('DriveBlob Parts')]
    #[DriveRoute(mutating: true, systemOnly: true)]
    public function createDriveBlobParts(DriveUploadPartsRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadReservationResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        static::requireExternalSpace($driveSpacesService->requireSpaceWithRight((int)$driveBlob->driveSpaceId));
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw new BadRequestException('The upload is no longer open.');
        }
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->buildReservation($driveBlob, $requestDto->partNumbers !== [] ? array_map('intval', $requestDto->partNumbers) : null);
        return $responseDto;
    }

    /**
     * @throws NotFoundException
     */
    public static function requireBlob(int $driveBlobId, DriveBlobsService $driveBlobsService): DriveBlob
    {
        $driveBlob = $driveBlobsService->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException(sprintf('Blob %d not found.', $driveBlobId));
        }
        return $driveBlob;
    }

    /**
     * @throws DriveServiceBadRequestException
     */
    public static function requireExternalSpace(DriveSpace $driveSpace): DriveSpace
    {
        if (!$driveSpace->isExternal()) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::NOT_EXTERNAL_SPACE, 'This route serves EXTERNAL spaces only.');
        }
        return $driveSpace;
    }
}

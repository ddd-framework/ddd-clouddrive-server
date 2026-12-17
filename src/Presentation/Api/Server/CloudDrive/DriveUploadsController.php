<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersions;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReservationResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReserveRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFileCopyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveReleasedBlobGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveReleasedBlobResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadCancelResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadCompleteRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Delete;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/**
 * F. Uploads and copies (docs/api.md F1, F2, F5-F8). The bytes go to the byte routes F3 / F4 below `/drive-content` with
 * the reservation's upload token ({@see DriveContentBytesController}).
 */
#[Route('/api/drive')]
class DriveUploadsController extends DriveServiceController
{
    public const int MAX_SCAN_WAIT_SECONDS = 60;

    /** F1: reserves an upload (quota, type rules, size); the reservation carries the byte URL and its upload token */
    #[Post('/spaces/{driveSpaceId}/uploads')]
    #[Summary('DriveUpload Reservation')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_UPLOAD)]
    public function reserveDriveUpload(DriveUploadReserveRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadReservationResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($requestDto));
        return $responseDto;
    }

    /** F2: the state of a running upload to resume it, with a fresh upload token (EXTERNAL spaces: K17) */
    #[Post('/uploads/{driveBlobId}/parts')]
    #[Summary('DriveUpload Parts')]
    #[DriveRoute(mutating: true)]
    public function createDriveUploadParts(DriveUploadPartsRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadReservationResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        $driveSpace = static::requireWritableSpaceOfBlob($driveBlob, $driveSpacesService);
        if ($driveSpace->isExternal()) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::EXTERNAL_SPACE_BLOB, 'A blob of an EXTERNAL space is resumed through the system route.');
        }
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->buildReservation($driveBlob, $requestDto->partNumbers !== [] ? array_map('intval', $requestDto->partNumbers) : null);
        return $responseDto;
    }

    /**
     * F5: completes an upload into a file: a new file or a new version on top of `expectedLatestVersionId`; a newer
     * version meanwhile is 200 with `isConflict`. `scanWaitSeconds` > 0 runs the scan inside the call (multi-tenant: waits
     * for its job, at most 10 s, {@see waitForScanOfWrittenFile()}).
     */
    #[Post('/uploads/{driveBlobId}/complete')]
    #[Summary('DriveUpload Completion')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function completeDriveUpload(DriveUploadCompleteRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService): DriveNodeGetResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        $driveSpace = static::requireWritableSpaceOfBlob($driveBlob, $driveSpacesService);
        $folderNode = static::findTargetFolder($driveSpace, $requestDto->folderNodeId, $requestDto->folderPath, $driveNodesService);
        $driveFileWriteFields = static::applyProviderMalwareScanClaim(DriveFileWriteFields::fromRequestArray($requestDto->fileWrite), $requestDto->providerMalwareScanMaxBytes);
        $driveFileWriteResult = $driveVersionsService->writeUploadedFile(
            $driveBlob,
            $folderNode,
            trim($requestDto->name),
            $requestDto->comment,
            $requestDto->expectedLatestVersionId,
            (bool)$requestDto->replaceExisting,
            (int)$requestDto->scanWaitSeconds > 0 ? false : null,
            $driveFileWriteFields,
            static::parseExpiry($requestDto->expiresAt)
        );
        static::waitForScanOfWrittenFile($driveFileWriteResult, (int)$driveBlob->id, $requestDto->scanWaitSeconds, $driveBlobsService);
        return static::buildWriteResponse($driveFileWriteResult);
    }

    /** F6: a released blob of the space with this SHA-256 and the live files showing it (404 none) */
    #[Get('/spaces/{driveSpaceId}/releasedBlobs/{sha256}')]
    #[Summary('DriveBlob Released By Hash')]
    #[DriveRoute]
    public function findDriveReleasedBlob(DriveReleasedBlobGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService, DriveVersionsService $driveVersionsService, DriveNodesService $driveNodesService): DriveReleasedBlobResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $sha256 = strtolower(trim($requestDto->sha256));
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new BadRequestException('sha256 is 64 hex characters.');
        }
        $driveBlob = $driveBlobsService->findReleasedBlobBySha256((int)$driveSpace->id, $sha256);
        if ($driveBlob === null) {
            throw new NotFoundException('No released blob of the space has this SHA-256.');
        }
        $driveNodes = new DriveNodes();
        foreach ($driveVersionsService->findVersionsOfBlob($driveBlob)->getElements() as $driveFileVersion) {
            $driveNode = $driveNodesService->find((int)$driveFileVersion->driveNodeId, false);
            if ($driveNode instanceof DriveNode && !$driveNode->isTrashed() && (int)$driveNode->currentVersionId === (int)$driveFileVersion->id) {
                $driveNodes->add($driveNode);
            }
        }
        $responseDto = new DriveReleasedBlobResponseDto();
        $responseDto->driveBlob = $driveBlob;
        $responseDto->items = $driveNodesService->buildListItems($driveNodes, $driveSpace);
        return $responseDto;
    }

    /**
     * F7: a copy Drive → Drive in one call: read right on the source, write right on the target (the path's space);
     * the content is copied inside the store (quota reserved in the target), written and ingested there;
     * `copiedFrom*` is the source's, whatever the caller sends; the source version's third-party mark
     * (`isContentUntrusted`) is carried onto the copy, whatever the caller sends.
     */
    #[Post('/spaces/{driveSpaceId}/copies')]
    #[Summary('DriveFile Copy')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function copyDriveFile(DriveFileCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService, DriveContentGrantsService $driveContentGrantsService): DriveNodeGetResponseDto
    {
        $sourceNode = $this->requireDriveNode($requestDto->sourceDriveNodeId, $driveNodesService);
        if (!$sourceNode->isFile()) {
            throw new BadRequestException('Only a file can be copied.');
        }
        $sourceVersionId = $requestDto->sourceDriveFileVersionId ?? $sourceNode->currentVersionId ?? null;
        $sourceVersion = $sourceVersionId !== null ? $driveVersionsService->find((int)$sourceVersionId, false) : null;
        if (!$sourceVersion instanceof DriveFileVersion || (int)$sourceVersion->driveNodeId !== (int)$sourceNode->id) {
            throw new NotFoundException('The source has no such released version.');
        }
        $sourceBlob = $driveContentGrantsService->resolveReadableBlobOfVersion($sourceNode, $sourceVersion);
        $targetSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $folderNode = static::findTargetFolder($targetSpace, $requestDto->targetFolderNodeId, $requestDto->targetFolderPath, $driveNodesService);
        $copiedBlob = $driveBlobsService->copyBlobIntoSpace($sourceBlob, $targetSpace);
        $driveFileWriteFields = DriveFileWriteFields::fromRequestArray($requestDto->fileWrite) ?? new DriveFileWriteFields();
        // F7 is a copy: COPY unless the caller names an origin (the upload path would write UPLOAD)
        $driveFileWriteFields->origin ??= DriveNode::ORIGIN_COPY;
        $driveFileWriteFields->copiedFromNodeId = (int)$sourceNode->id;
        $driveFileWriteFields->copiedFromVersionId = (int)$sourceVersion->id;
        // a copy keeps the third-party mark of its source (raised, never lowered by the caller)
        if ((bool)($sourceVersion->isContentUntrusted ?? false)) {
            $driveFileWriteFields->isContentUntrusted = true;
        }
        $name = $requestDto->name !== null && trim($requestDto->name) !== '' ? trim($requestDto->name) : (string)$sourceNode->name;
        $driveFileWriteResult = $driveVersionsService->writeUploadedFile(
            $copiedBlob,
            $folderNode,
            $name,
            $requestDto->comment,
            $requestDto->expectedLatestVersionId,
            false,
            (int)$requestDto->scanWaitSeconds > 0 ? false : null,
            $driveFileWriteFields,
            null,
            true
        );
        static::waitForScanOfWrittenFile($driveFileWriteResult, (int)$copiedBlob->id, $requestDto->scanWaitSeconds, $driveBlobsService);
        return static::buildWriteResponse($driveFileWriteResult);
    }

    /** F8: gives up an UPLOADING blob: aborted, its bytes back at once, FAILED; repeatable (400 any other state) */
    #[Delete('/uploads/{driveBlobId}')]
    #[Summary('DriveUpload Cancel')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function cancelDriveUpload(DriveBlobRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveBlobsService $driveBlobsService): DriveUploadCancelResponseDto
    {
        $driveBlob = static::requireBlob($requestDto->driveBlobId, $driveBlobsService);
        static::requireWritableSpaceOfBlob($driveBlob, $driveSpacesService);
        $responseDto = new DriveUploadCancelResponseDto();
        $responseDto->releasedBytes = $driveBlobsService->cancelUpload($driveBlob);
        $responseDto->driveBlobId = (int)$driveBlob->id;
        $responseDto->state = (string)$driveBlob->state;
        return $responseDto;
    }

    /**
     * F5's `providerMalwareScanMaxBytes` onto the write fields: only for a copy's import origin (`origin` IMPORT and an
     * `importProvider` of the form of {@see DriveFileVersion::IMPORT_NAME_PATTERN}) and a limit above 0; F7, G6 and the
     * working copies never carry it. Answers the fields (null stays null without a claim).
     *
     * @throws DriveServiceBadRequestException `PROVIDER_SCAN_CLAIM_INVALID`
     */
    public static function applyProviderMalwareScanClaim(?DriveFileWriteFields $driveFileWriteFields, ?int $providerMalwareScanMaxBytes): ?DriveFileWriteFields
    {
        if ($providerMalwareScanMaxBytes === null) {
            return $driveFileWriteFields;
        }
        $importProvider = $driveFileWriteFields?->importProvider;
        if ($providerMalwareScanMaxBytes < 1
            || $driveFileWriteFields?->origin !== DriveNode::ORIGIN_IMPORT
            || $importProvider === null
            || preg_match(DriveFileVersion::IMPORT_NAME_PATTERN, $importProvider) !== 1
        ) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::PROVIDER_SCAN_CLAIM_INVALID,
                'providerMalwareScanMaxBytes is a limit above 0 of a copy from a connected drive: fileWrite.origin IMPORT and fileWrite.importProvider.'
            );
        }
        $driveFileWriteFields->providerMalwareScanMaxBytes = $providerMalwareScanMaxBytes;
        return $driveFileWriteFields;
    }

    public static function buildUploadRequest(DriveUploadReserveRequestDto $requestDto): DriveUploadRequest
    {
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = $requestDto->sizeBytes;
        $driveUploadRequest->contentType = $requestDto->contentType;
        $driveUploadRequest->contentMd5 = $requestDto->contentMd5;
        $driveUploadRequest->sha256 = $requestDto->sha256 !== null ? strtolower($requestDto->sha256) : null;
        $driveUploadRequest->idempotencyKey = $requestDto->idempotencyKey;
        $driveUploadRequest->fileName = $requestDto->fileName !== null && trim($requestDto->fileName) !== '' ? trim($requestDto->fileName) : null;
        return $driveUploadRequest;
    }

    /**
     * The blob of an upload (404 without it)
     *
     * @throws NotFoundException
     */
    public static function requireBlob(int $driveBlobId, DriveBlobsService $driveBlobsService): DriveBlob
    {
        $driveBlob = $driveBlobsService->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException('Upload not found.');
        }
        return $driveBlob;
    }

    /**
     * The space of `$driveBlob` with the write right (404 otherwise)
     *
     * @throws NotFoundException
     */
    public static function requireWritableSpaceOfBlob(DriveBlob $driveBlob, DriveSpacesService $driveSpacesService): DriveSpace
    {
        return $driveSpacesService->requireSpaceWithRight((int)$driveBlob->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
    }

    /**
     * The target folder: by id, by path (created when missing) or the root
     *
     * @throws NotFoundException
     * @throws BadRequestException
     */
    public static function findTargetFolder(DriveSpace $driveSpace, ?int $folderNodeId, ?string $folderPath, DriveNodesService $driveNodesService): DriveNode
    {
        if ($folderNodeId !== null) {
            $folderNode = $driveNodesService->findNodeOfSpace($driveSpace, $folderNodeId);
        } elseif ($folderPath !== null && trim($folderPath, " /") !== '') {
            $folderNode = $driveNodesService->findOrCreateFolderPath($driveSpace, trim($folderPath, " /"));
        } else {
            $folderNode = $driveNodesService->findRootNode($driveSpace);
        }
        if ($folderNode === null || !$folderNode->isFolder()) {
            throw new NotFoundException('Target folder not found.');
        }
        return $folderNode;
    }

    /**
     * @throws BadRequestException
     */
    public static function parseExpiry(?string $expiresAt): ?DateTime
    {
        if ($expiresAt === null || trim($expiresAt) === '') {
            return null;
        }
        $timestamp = strtotime(trim($expiresAt));
        if ($timestamp === false) {
            throw new BadRequestException('expiresAt is a date-time (ISO 8601).');
        }
        return DateTime::fromTimestamp($timestamp);
    }

    /**
     * The answer of a write: the node, or 200 with `isConflict`; no node at all is a 400
     *
     * @throws BadRequestException
     */
    /**
     * Multi-tenant with `scanWaitSeconds` (F5, F7): the scan runs in an ingest consumer, so the write is committed
     * first, with the operation's result ({@see DriveOperationsService::completeCurrentOperationAndCommit()}), then the call waits up to min(scanWaitSeconds, {@see DriveBlobsService::MAX_SCAN_WAIT_SECONDS}) for the
     * job ({@see DriveBlobsService::waitForIngestOfBlob()}), holding its gateway slot (the tenant's web share), and the
     * written file is read again: the answer shows the state reached. Single-tenant the scan already ran in the call.
     */
    public static function waitForScanOfWrittenFile(DriveFileWriteResult $driveFileWriteResult, int $driveBlobId, ?int $scanWaitSeconds, DriveBlobsService $driveBlobsService): void
    {
        $waitSeconds = min(max(0, (int)$scanWaitSeconds), DriveBlobsService::MAX_SCAN_WAIT_SECONDS);
        if ($waitSeconds === 0 || $driveFileWriteResult->driveNode === null || !DriveTenantContextService::instance()->isMultiTenantMode()) {
            return;
        }
        /** @var DriveOperationsService $driveOperationsService */
        $driveOperationsService = DDDService::instance()->getService(DriveOperationsService::class);
        // the result is stored with the write before the wait: a failed wait or a process that dies in it leaves the
        // key DONE, and a retry replays it instead of writing again
        $driveOperationsService->completeCurrentOperationAndCommit(200, [
            'driveNodeId' => (int)$driveFileWriteResult->driveNode->id,
            'isConflict' => $driveFileWriteResult->isConflict ? true : null,
            'conflictReason' => $driveFileWriteResult->isConflict ? $driveFileWriteResult->conflictReason : null,
        ]);
        $driveBlobsService->waitForIngestOfBlob($driveBlobId, $waitSeconds);
        $driveNodeId = (int)$driveFileWriteResult->driveNode->id;
        $doctrineEntityRegistry = DoctrineEntityRegistry::getInstance();
        $doctrineEntityRegistry->forgetEntity(DBDriveNode::class, $driveNodeId);
        if ($driveFileWriteResult->driveFileVersion !== null) {
            $doctrineEntityRegistry->forgetEntity(DBDriveFileVersion::class, (int)$driveFileWriteResult->driveFileVersion->id);
        }
        $doctrineEntityRegistry->forgetSetsOfRepoClass(DBDriveFileVersions::class);
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        $reloadedNode = $driveNodesService->find($driveNodeId, false);
        if ($reloadedNode instanceof DriveNode) {
            $driveFileWriteResult->driveNode = $reloadedNode;
        }
    }

    public static function buildWriteResponse(DriveFileWriteResult $driveFileWriteResult): DriveNodeGetResponseDto
    {
        if ($driveFileWriteResult->driveNode === null) {
            throw new BadRequestException('Not written: ' . $driveFileWriteResult->conflictReason);
        }
        $responseDto = DriveServerResponses::buildNodeResponse($driveFileWriteResult->driveNode);
        if ($driveFileWriteResult->isConflict) {
            $responseDto->isConflict = true;
            $responseDto->conflictReason = $driveFileWriteResult->conflictReason;
        }
        return $responseDto;
    }
}

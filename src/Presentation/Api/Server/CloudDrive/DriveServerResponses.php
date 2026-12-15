<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Server\WorkingCopies\DriveStagedUpload;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedUploads;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobCaptionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCopyOriginsService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceTransfersService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveWorkingCopiesService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTransferResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReservationResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveBlobGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStagedUploadsResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyGetResponseDto;
use Throwable;

/**
 * The answers of the service built from ids: used by the controllers and by the replay of an operation key (docs/api.md
 * 4.2: a replay rebuilds the answer from the current state of the stored ids, under the replaying call's context).
 */
class DriveServerResponses
{
    /** @var string The wire shape of a picture's AI description (ddd-clouddrive 2.22.0; absent before) */
    public const string AI_DESCRIPTION_CLASS = 'DDD\\Domain\\CloudDrive\\Entities\\Nodes\\DriveNodeAiDescription';

    public static function buildNodeResponse(DriveNode $driveNode): DriveNodeGetResponseDto
    {
        $driveNodesService = static::service(DriveNodesService::class);
        $responseDto = new DriveNodeGetResponseDto();
        $responseDto->driveNode = $driveNode;
        $responseDto->path = $driveNodesService->buildPath($driveNode);
        $responseDto->ancestors = $driveNodesService->findAncestors($driveNode);
        $responseDto->driveFileVersions = $driveNode->isFile() ? static::service(DriveVersionsService::class)->findVersionsOfNode($driveNode, 50) : null;
        $responseDto->copyOrigin = static::service(DriveCopyOriginsService::class)->findCopyOriginOfNode($driveNode);
        static::applyAiDescription($responseDto, $driveNode);
        $driveSpace = static::service(DriveSpacesService::class)->findSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_READ);
        if ($driveSpace !== null) {
            $driveNodes = new DriveNodes();
            $driveNodes->add($driveNode);
            $responseDto->item = $driveNodesService->buildListItems($driveNodes, $driveSpace)->first();
        }
        return $responseDto;
    }

    /**
     * The picture's machine caption as `aiDescription` of a single-node answer (list answers never carry it): only with
     * a client release whose `DriveNodeGetResponseDto` declares the field (ddd-clouddrive 2.22.0), only for a file whose
     * current version is a captioned picture. A failing read leaves the field out, never the answer.
     */
    public static function applyAiDescription(DriveNodeGetResponseDto $responseDto, DriveNode $driveNode): void
    {
        if (!property_exists($responseDto, 'aiDescription') || !class_exists(self::AI_DESCRIPTION_CLASS)) {
            return;
        }
        try {
            $driveBlobCaption = static::service(DriveBlobCaptionsService::class)->findCaptionOfNode($driveNode);
        } catch (Throwable) {
            return;
        }
        if ($driveBlobCaption === null) {
            return;
        }
        $aiDescriptionClass = self::AI_DESCRIPTION_CLASS;
        $aiDescription = new $aiDescriptionClass();
        $aiDescription->text = $driveBlobCaption->text;
        $aiDescription->generatedAt = $driveBlobCaption->generatedAt;
        $aiDescription->model = $driveBlobCaption->model;
        $aiDescription->isAiGenerated = true;
        $aiDescription->languageCode = $driveBlobCaption->languageCode;
        $responseDto->aiDescription = $aiDescription;
    }

    /**
     * @throws NotFoundException
     */
    public static function buildNodeResponseOfId(int $driveNodeId): DriveNodeGetResponseDto
    {
        $driveNode = static::service(DriveNodesService::class)->find($driveNodeId, false);
        if (!$driveNode instanceof DriveNode) {
            throw new NotFoundException(sprintf('Drive node %d not found.', $driveNodeId));
        }
        return static::buildNodeResponse($driveNode);
    }

    public static function buildSpaceResponse(DriveSpace $driveSpace): DriveSpaceGetResponseDto
    {
        $driveSpacesService = static::service(DriveSpacesService::class);
        $driveSpacesService->applyScopeKeysForSystem($driveSpace);
        $responseDto = new DriveSpaceGetResponseDto();
        $responseDto->driveSpace = $driveSpace;
        $responseDto->item = $driveSpacesService->buildSpaceListItem(
            $driveSpace,
            $driveSpacesService->hasRightOnSpace($driveSpace, DBDriveSpace::RIGHT_WRITE),
            $driveSpacesService->hasRightOnSpace($driveSpace, DBDriveSpace::RIGHT_MANAGE),
            null,
            $driveSpacesService->hasRightOnSpace($driveSpace, DBDriveSpace::RIGHT_EMPTY_TRASH)
        );
        return $responseDto;
    }

    /**
     * @throws NotFoundException
     */
    public static function buildSpaceResponseOfId(int $driveSpaceId): DriveSpaceGetResponseDto
    {
        $driveSpacesService = static::service(DriveSpacesService::class);
        $driveSpace = $driveSpacesService->findSpaceWithRight($driveSpaceId, DBDriveSpace::RIGHT_READ);
        if ($driveSpace === null) {
            throw new NotFoundException(sprintf('Drive space %d not found.', $driveSpaceId));
        }
        return static::buildSpaceResponse($driveSpace);
    }

    public static function buildWorkingCopyResponse(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyGetResponseDto
    {
        $responseDto = new DriveWorkingCopyGetResponseDto();
        $responseDto->driveWorkingCopy = $driveWorkingCopy;
        return $responseDto;
    }

    /**
     * @throws NotFoundException
     */
    public static function buildWorkingCopyResponseOfId(int $driveWorkingCopyId): DriveWorkingCopyGetResponseDto
    {
        $driveWorkingCopy = static::service(DriveWorkingCopiesService::class)->find($driveWorkingCopyId, false);
        if (!$driveWorkingCopy instanceof DriveWorkingCopy) {
            throw new NotFoundException(sprintf('Working copy %d not found.', $driveWorkingCopyId));
        }
        return static::buildWorkingCopyResponse($driveWorkingCopy);
    }

    public static function buildBlobResponse(DriveBlob $driveBlob): DriveBlobGetResponseDto
    {
        $responseDto = new DriveBlobGetResponseDto();
        $responseDto->driveBlob = $driveBlob;
        return $responseDto;
    }

    /**
     * @throws NotFoundException
     */
    public static function buildBlobResponseOfId(int $driveBlobId): DriveBlobGetResponseDto
    {
        $driveBlob = static::service(DriveBlobsService::class)->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException(sprintf('Blob %d not found.', $driveBlobId));
        }
        return static::buildBlobResponse($driveBlob);
    }

    /**
     * The staged uploads of an I8 call again from their paths and blob ids: each with fresh working-copy URLs and
     * token (a replay of I8; tokens are never stored)
     *
     * @param array<int, array{0: string, 1: int}> $stagedUploads
     * @throws NotFoundException
     */
    public static function buildStagedUploadsResponse(int $driveWorkingCopyId, array $stagedUploads): DriveStagedUploadsResponseDto
    {
        $driveWorkingCopiesService = static::service(DriveWorkingCopiesService::class);
        $driveWorkingCopy = $driveWorkingCopiesService->find($driveWorkingCopyId, false);
        if (!$driveWorkingCopy instanceof DriveWorkingCopy) {
            throw new NotFoundException(sprintf('Working copy %d not found.', $driveWorkingCopyId));
        }
        $driveBlobsService = static::service(DriveBlobsService::class);
        $driveStagedUploads = new DriveStagedUploads();
        foreach ($stagedUploads as [$path, $driveBlobId]) {
            $driveBlob = $driveBlobsService->find((int)$driveBlobId, false);
            if (!$driveBlob instanceof DriveBlob) {
                throw new NotFoundException(sprintf('Blob %d not found.', (int)$driveBlobId));
            }
            $driveStagedUpload = new DriveStagedUpload();
            $driveStagedUpload->path = (string)$path;
            $driveStagedUpload->stagedBlob = $driveWorkingCopiesService->buildStagedBlobUpload($driveWorkingCopy, $driveBlobsService->buildReservation($driveBlob));
            $driveStagedUploads->add($driveStagedUpload);
        }
        $responseDto = new DriveStagedUploadsResponseDto();
        $responseDto->stagedUploads = $driveStagedUploads;
        return $responseDto;
    }

    /**
     * The reservation of a blob again (a replay of F1/K9/K15 issues a fresh upload token)
     *
     * @throws NotFoundException
     */
    public static function buildUploadReservationResponseOfBlobId(int $driveBlobId): DriveUploadReservationResponseDto
    {
        $driveBlobsService = static::service(DriveBlobsService::class);
        $driveBlob = $driveBlobsService->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException(sprintf('Blob %d not found.', $driveBlobId));
        }
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $driveBlobsService->buildReservation($driveBlob);
        return $responseDto;
    }

    /**
     * @throws NotFoundException
     */
    public static function buildTransferResponseOfId(int $driveTransferId): DriveSpaceTransferResponseDto
    {
        $driveTransfer = static::service(DriveTransfersService::class)->findTransfer($driveTransferId);
        if ($driveTransfer === null) {
            throw new NotFoundException(sprintf('Transfer %d not found.', $driveTransferId));
        }
        $responseDto = new DriveSpaceTransferResponseDto();
        $responseDto->result = static::service(DriveSpaceTransfersService::class)->buildResultOfTransfer($driveTransfer);
        return $responseDto;
    }

    /**
     * @template T of object
     * @param class-string<T> $serviceClass
     * @return T
     */
    public static function service(string $serviceClass): object
    {
        /** @var T $service */
        $service = DDDService::instance()->getService($serviceClass);
        return $service;
    }
}

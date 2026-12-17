<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveProviderMalwareScansService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileVersionState;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileVersionStates;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveVersionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileVersionsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveVersionRestoreRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashedVersionsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveVersionsBulkRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkResponseDto;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFileVersionStatesResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveNodeBytesGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveVersionRescanRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveVersionRescanResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveVersionsQueryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;
use Symfony\Component\HttpFoundation\Response;

/** D. Versions (docs/api.md D1-D5) */
#[Route('/api/drive')]
class DriveVersionsController extends DriveServiceController
{
    public const int MAX_QUERIED_VERSIONS = 500;

    public const int DEFAULT_MAX_BYTES_READ = 16 * 1024 * 1024;

    /** D1: the version history of a file, newest first (at most 500); principal keys only */
    #[Get('/nodes/{driveNodeId}/versions')]
    #[Summary('DriveFileVersions List')]
    #[DriveRoute]
    public function listDriveFileVersions(DriveNodeGetRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService): DriveFileVersionsGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $responseDto = new DriveFileVersionsGetResponseDto();
        $responseDto->items = $driveVersionsService->buildVersionListItems($driveNode, $driveVersionsService->findVersionsOfNode($driveNode, 500));
        return $responseDto;
    }

    /** D2: makes an older version the newest again (400 when blocked or pending) */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/restore')]
    #[Summary('DriveFileVersion Restore')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function restoreDriveFileVersion(DriveVersionRestoreRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService): DriveNodeGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $driveFileVersion = $driveVersionsService->find($requestDto->driveFileVersionId, false);
        if (!$driveFileVersion instanceof DriveFileVersion || (int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            throw new NotFoundException('Version not found.');
        }
        $driveFileWriteResult = $driveVersionsService->restoreVersion($driveNode, $driveFileVersion);
        if ($driveFileWriteResult->isConflict) {
            throw new BadRequestException('Not restored: ' . $driveFileWriteResult->conflictReason);
        }
        return DriveServerResponses::buildNodeResponse($driveFileWriteResult->driveNode ?? $driveNode);
    }

    /**
     * D6: puts an older version in the trash on its own (write right; never the current or the newest version: 400
     * `VERSION_IS_CURRENT` / `VERSION_IS_LATEST`); answers the file's history without it
     */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/trash')]
    #[Summary('DriveFileVersion Trash')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function trashDriveFileVersion(DriveVersionRestoreRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService): DriveFileVersionsGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $driveVersionsService->trashVersion($driveNode, $this->requireVersionOfNode($driveNode, $requestDto->driveFileVersionId, $driveVersionsService));
        return $this->buildVersionsResponse($driveNode, $driveVersionsService);
    }

    /** D7: puts a trashed version back into the file's history (write right; not as the current version) */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/trash/restore')]
    #[Summary('DriveFileVersion Restore From Trash')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function restoreTrashedDriveFileVersion(DriveVersionRestoreRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService): DriveFileVersionsGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $driveVersionsService->restoreTrashedVersion($driveNode, $this->requireVersionOfNode($driveNode, $requestDto->driveFileVersionId, $driveVersionsService));
        return $this->buildVersionsResponse($driveNode, $driveVersionsService);
    }

    /** D8: one page of the versions a space holds in its trash on their own, most recently trashed first (read right) */
    #[Get('/spaces/{driveSpaceId}/trash/versions')]
    #[Summary('DriveFileVersions Trash List')]
    #[DriveRoute]
    public function listTrashedDriveFileVersions(DriveTrashGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveVersionsService $driveVersionsService): DriveTrashedVersionsGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $limit = max(1, min(DriveNodesService::MAX_LIST_LIMIT, $requestDto->limit ?? 100));
        $offset = DriveNodesService::parseOffsetCursor($requestDto->cursor) ?? 0;
        // one row more than the page: a next cursor only when there is a next entry (no empty last page)
        $foundVersions = $driveVersionsService->findTrashedVersions($driveSpace, $offset, $limit + 1);
        $trashedVersions = new DriveFileVersions();
        foreach (array_slice($foundVersions->getElements(), 0, $limit) as $trashedVersion) {
            $trashedVersions->add($trashedVersion);
        }
        $responseDto = new DriveTrashedVersionsGetResponseDto();
        $responseDto->items = $driveVersionsService->buildTrashedVersionItems($driveSpace, $trashedVersions);
        $responseDto->nextCursor = $foundVersions->count() > $limit ? DriveNodesService::buildOffsetCursor($offset + $limit) : null;
        return $responseDto;
    }

    /** D9: deletes trashed versions for good, now (at most 200; EMPTY_TRASH, like G4); `skipped` names version ids */
    #[Post('/spaces/{driveSpaceId}/versions/purge')]
    #[Summary('DriveFileVersions Purge')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function purgeTrashedDriveFileVersions(DriveVersionsBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveMaintenanceService $driveMaintenanceService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveMaintenanceService->purgeTrashedVersions($driveSpace, $requestDto->driveFileVersionIds);
        return $responseDto;
    }

    /** D3: scans a version's blob again (write right on its space) */
    #[Post('/versions/{driveFileVersionId}/rescan')]
    #[Summary('DriveFileVersion Rescan')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function rescanDriveFileVersion(DriveVersionRescanRequestDto $requestDto, DriveVersionsService $driveVersionsService, DriveBlobsService $driveBlobsService, DriveSpacesService $driveSpacesService): DriveVersionRescanResponseDto
    {
        $driveFileVersion = $driveVersionsService->find($requestDto->driveFileVersionId, false);
        if (!$driveFileVersion instanceof DriveFileVersion) {
            throw new NotFoundException('Version not found.');
        }
        $driveSpacesService->requireSpaceWithRight((int)$driveFileVersion->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveBlob = $driveBlobsService->find((int)$driveFileVersion->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException('The content of the version is gone.');
        }
        $responseDto = new DriveVersionRescanResponseDto();
        $responseDto->isQueued = DriveTenantContextService::instance()->isMultiTenantMode();
        $responseDto->state = $driveVersionsService->rescanBlob($driveBlob);
        return $responseDto;
    }

    /** D4: the released bytes of the current or a named version, at most `maxBytes` (404 not released; 404 `CONTENT_TOO_LARGE`, `CONTENT_OBJECT_MISSING`) */
    #[Get('/nodes/{driveNodeId}/bytes')]
    #[Summary('DriveNode Bytes')]
    #[DriveRoute]
    public function getDriveNodeBytes(DriveNodeBytesGetRequestDto $requestDto, DriveNodesService $driveNodesService, DriveVersionsService $driveVersionsService, DriveChangesService $driveChangesService): Response
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        if (!$driveNode->isFile()) {
            throw new BadRequestException('A folder has no bytes.');
        }
        $versionId = $requestDto->versionId ?? $driveNode->currentVersionId ?? null;
        $driveFileVersion = $versionId !== null ? $driveVersionsService->find((int)$versionId, false) : null;
        if (!$driveFileVersion instanceof DriveFileVersion || (int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            throw new NotFoundException('The file has no released version.');
        }
        $ceiling = (int)(DriveServerSettings::get('settings.maxBytesRead') ?? self::DEFAULT_MAX_BYTES_READ);
        $maxBytes = max(1, min($ceiling, $requestDto->maxBytes ?? $ceiling));
        // 404 `CONTENT_TOO_LARGE` above maxBytes, 404 `CONTENT_OBJECT_MISSING` when the store lacks the content
        $contentBytes = $driveVersionsService->readVersionContent($driveNode, $driveFileVersion, $maxBytes);
        // a READ_ONLY credential (a workspace on production data) reads without recording: no change event is written
        if ($requestDto->recordsAgentRead && !DriveCallContextService::instance()->getClaims()->isReadOnly()) {
            $driveChangesService->recordChange($driveNode, DriveChangeEvent::EVENT_READ_BY_AGENT, (int)$driveFileVersion->id, $driveNodesService->buildPath($driveNode));
        }
        $response = new Response($contentBytes, Response::HTTP_OK, [
            'Content-Type' => 'application/octet-stream',
            'X-Drive-File-Version-Id' => (string)(int)$driveFileVersion->id,
        ]);
        DriveContentStreamsService::applyByteAnswerHeaders($response);
        return $response;
    }

    /** D5: versions by id (at most 500) with their blob's state; versions of unreadable spaces are left out */
    #[Post('/versions/query')]
    #[Summary('DriveFileVersions By Ids')]
    #[DriveRoute]
    public function queryDriveFileVersions(DriveVersionsQueryRequestDto $requestDto, DriveVersionsService $driveVersionsService, DriveBlobsService $driveBlobsService, DriveSpacesService $driveSpacesService): DriveFileVersionStatesResponseDto
    {
        $driveFileVersionIds = array_values(array_unique(array_map('intval', $requestDto->driveFileVersionIds)));
        if (count($driveFileVersionIds) > self::MAX_QUERIED_VERSIONS) {
            throw new BadRequestException(sprintf('At most %d version ids.', self::MAX_QUERIED_VERSIONS));
        }
        $driveFileVersions = $driveFileVersionIds !== [] ? $driveVersionsService->findVersionsByIds($driveFileVersionIds) : null;
        $readableSpaceIds = [];
        $driveBlobIds = [];
        foreach ($driveFileVersions?->getElements() ?? [] as $driveFileVersion) {
            $driveBlobIds[] = (int)$driveFileVersion->driveBlobId;
        }
        $driveBlobsById = [];
        foreach ($driveBlobIds !== [] ? $driveBlobsService->findBlobsByIds(array_values(array_unique($driveBlobIds)))->getElements() : [] as $driveBlob) {
            $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
        }
        $responseDto = new DriveFileVersionStatesResponseDto();
        $responseDto->items = new DriveFileVersionStates();
        foreach ($driveFileVersions?->getElements() ?? [] as $driveFileVersion) {
            $driveSpaceId = (int)$driveFileVersion->driveSpaceId;
            if ($requestDto->driveSpaceId !== null && $driveSpaceId !== $requestDto->driveSpaceId) {
                continue;
            }
            $readableSpaceIds[$driveSpaceId] ??= $driveSpacesService->findSpaceWithRight($driveSpaceId, DBDriveSpace::RIGHT_READ) !== null;
            if (!$readableSpaceIds[$driveSpaceId]) {
                continue;
            }
            $driveBlob = $driveBlobsById[(int)$driveFileVersion->driveBlobId] ?? null;
            $driveFileVersionState = new DriveFileVersionState();
            $driveFileVersionState->driveFileVersion = $driveFileVersion;
            $driveFileVersionState->driveNodeId = (int)$driveFileVersion->driveNodeId;
            $driveFileVersionState->blobState = $driveBlob?->state;
            $driveFileVersionState->blobStateReasonCode = DriveProviderMalwareScansService::findStateReasonCodeForCaller($driveBlob);
            $driveFileVersionState->scanVerdictOrigin = DriveProviderMalwareScansService::findScanVerdictOriginOfBlob($driveBlob);
            $driveFileVersionState->blobCreatedAt = $driveBlob?->changeHistory?->createdTime ?? null;
            $responseDto->items->add($driveFileVersionState);
        }
        return $responseDto;
    }

    /** @throws NotFoundException */
    protected function requireVersionOfNode(DriveNode $driveNode, int $driveFileVersionId, DriveVersionsService $driveVersionsService): DriveFileVersion
    {
        $driveFileVersion = $driveVersionsService->find($driveFileVersionId, false);
        if (!$driveFileVersion instanceof DriveFileVersion || (int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            throw new NotFoundException('Version not found.');
        }
        return $driveFileVersion;
    }

    protected function buildVersionsResponse(DriveNode $driveNode, DriveVersionsService $driveVersionsService): DriveFileVersionsGetResponseDto
    {
        $responseDto = new DriveFileVersionsGetResponseDto();
        $responseDto->items = $driveVersionsService->buildVersionListItems($driveNode, $driveVersionsService->findVersionsOfNode($driveNode, 500));
        return $responseDto;
    }
}

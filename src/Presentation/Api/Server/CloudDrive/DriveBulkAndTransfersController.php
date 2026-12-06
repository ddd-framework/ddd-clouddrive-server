<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodeCopiesService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceTransfersService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesTransferRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTransferPreviewResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTransferResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveNodesCopyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveNodesCopyResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveTransferGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/** G. Bulk (G1-G6) and H. transfers between spaces (H1-H4) */
#[Route('/api/drive')]
class DriveBulkAndTransfersController extends DriveServiceController
{
    /** G1: moves nodes of a space into one of its folders (at most 200; what cannot move is skipped with its reason) */
    #[Post('/spaces/{driveSpaceId}/nodes/move')]
    #[Summary('DriveNodes Bulk Move')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function moveDriveNodes(DriveNodesBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $targetFolderNode = $requestDto->targetFolderNodeId !== null
            ? $driveNodesService->findNodeOfSpace($driveSpace, $requestDto->targetFolderNodeId)
            : $driveNodesService->findRootNode($driveSpace);
        if ($targetFolderNode === null) {
            throw new NotFoundException('Target folder not found.');
        }
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveNodesService->moveNodes($driveSpace, $requestDto->driveNodeIds, $targetFolderNode);
        return $responseDto;
    }

    /**
     * G6: copies files and folders of a space into a folder of the same or another space (at most 500; folders with
     * their subtree, at most 5000 nodes; read right on the source, write right on the target; only released files,
     * the rest left out with its reason; one item per node asked for)
     */
    #[Post('/spaces/{driveSpaceId}/nodes/copy')]
    #[Summary('DriveNodes Bulk Copy')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function copyDriveNodes(DriveNodesCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodeCopiesService $driveNodeCopiesService): DriveNodesCopyResponseDto
    {
        $sourceSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_READ);
        $targetSpace = $requestDto->targetDriveSpaceId !== null && $requestDto->targetDriveSpaceId !== (int)$sourceSpace->id
            ? $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DBDriveSpace::RIGHT_WRITE)
            : $driveSpacesService->requireSpaceWithRight((int)$sourceSpace->id, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveNodesCopyResponseDto();
        $responseDto->result = $driveNodeCopiesService->copyNodes(
            $sourceSpace,
            $requestDto->driveNodeIds,
            $targetSpace,
            $requestDto->targetFolderNodeId,
            $requestDto->copyNameTemplate,
            $requestDto->copyNameTemplateNumbered
        );
        return $responseDto;
    }

    /** G2: moves nodes of a space to its trash (at most 200; folders with their subtree) */
    #[Post('/spaces/{driveSpaceId}/nodes/trash')]
    #[Summary('DriveNodes Bulk Trash')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function trashDriveNodes(DriveNodesBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveNodesService->trashNodes($driveSpace, $requestDto->driveNodeIds);
        return $responseDto;
    }

    /** G3: restores trashed nodes of a space (at most 200) */
    #[Post('/spaces/{driveSpaceId}/nodes/restore')]
    #[Summary('DriveNodes Bulk Restore')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function restoreDriveNodes(DriveNodesBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveNodesService->restoreNodes($driveSpace, $requestDto->driveNodeIds);
        return $responseDto;
    }

    /** G4: deletes trashed nodes for good, now (at most 200; EMPTY_TRASH: MANAGE, or WRITE with a grant's `canEmptyTrash`) */
    #[Post('/spaces/{driveSpaceId}/nodes/purge')]
    #[Summary('DriveNodes Purge')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function purgeDriveNodes(DriveNodesBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveMaintenanceService $driveMaintenanceService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveMaintenanceService->purgeTrashedNodes($driveSpace, $requestDto->driveNodeIds);
        return $responseDto;
    }

    /** G5: empties the trash for good, at most 200 per call (`hasMore`; EMPTY_TRASH, as G4) */
    #[Post('/spaces/{driveSpaceId}/trash/empty')]
    #[Summary('DriveTrash Empty')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function emptyDriveTrash(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveMaintenanceService $driveMaintenanceService): DriveNodesBulkResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $responseDto = new DriveNodesBulkResponseDto();
        $responseDto->result = $driveMaintenanceService->emptyTrash($driveSpace);
        return $responseDto;
    }

    /** H1: what a transfer would do; nothing is written (`lostLinks` stays empty: the host adds its own) */
    #[Post('/spaces/{driveSpaceId}/nodes/transfer/preview')]
    #[Summary('DriveNodes Transfer Preview')]
    #[DriveRoute]
    public function previewDriveNodesTransfer(DriveNodesTransferRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveSpaceTransfersService $driveSpaceTransfersService): DriveSpaceTransferPreviewResponseDto
    {
        $targetDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveSpaceTransferPreviewResponseDto();
        $responseDto->preview = $driveSpaceTransfersService->previewTransfer(
            static::findTransferNodes($requestDto, $driveSpacesService),
            $targetDriveSpace,
            static::findTransferTargetFolder($requestDto, $targetDriveSpace)
        );
        return $responseDto;
    }

    /**
     * H2 step 1: the target is written, the source stays untouched and locked; synchronous: PREPARED with the id
     * mapping, `asyncTransfer`: QUEUED and later TRANSFER_PREPARED in the feed
     */
    #[Post('/spaces/{driveSpaceId}/nodes/transfer')]
    #[Summary('DriveNodes Transfer')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_TRANSFER)]
    public function transferDriveNodes(DriveNodesTransferRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveSpaceTransfersService $driveSpaceTransfersService): DriveSpaceTransferResponseDto
    {
        $targetDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveSpaceTransferResponseDto();
        $responseDto->result = $driveSpaceTransfersService->transferNodes(
            static::findTransferNodes($requestDto, $driveSpacesService),
            $targetDriveSpace,
            static::findTransferTargetFolder($requestDto, $targetDriveSpace)
        );
        return $responseDto;
    }

    /** H3: a transfer (read right on its source or target space; 404 otherwise) */
    #[Get('/transfers/{driveTransferId}')]
    #[Summary('DriveTransfer Details')]
    #[DriveRoute]
    public function getDriveTransfer(DriveTransferGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveTransfersService $driveTransfersService): DriveSpaceTransferResponseDto
    {
        static::requireTransfer($requestDto->driveTransferId, DBDriveSpace::RIGHT_READ, $driveSpacesService, $driveTransfersService);
        return DriveServerResponses::buildTransferResponseOfId($requestDto->driveTransferId);
    }

    /** H4 step 2: purges the moved source nodes at once; repeatable; 409 `TRANSFER_NOT_PREPARED` (write right on the source) */
    #[Post('/transfers/{driveTransferId}/finalize')]
    #[Summary('DriveTransfer Finalize')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_TRANSFER)]
    public function finalizeDriveTransfer(DriveTransferGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveTransfersService $driveTransfersService, DriveSpaceTransfersService $driveSpaceTransfersService): DriveSpaceTransferResponseDto
    {
        $driveTransfer = static::requireTransfer($requestDto->driveTransferId, DBDriveSpace::RIGHT_WRITE, $driveSpacesService, $driveTransfersService);
        $responseDto = new DriveSpaceTransferResponseDto();
        $responseDto->result = $driveSpaceTransfersService->finalizeTransfer($driveTransfer);
        return $responseDto;
    }

    /**
     * A transfer the caller may see: READ = its source or target space readable, WRITE = its source space writable
     *
     * @throws NotFoundException
     */
    public static function requireTransfer(int $driveTransferId, string $right, DriveSpacesService $driveSpacesService, DriveTransfersService $driveTransfersService): DriveTransfer
    {
        $driveTransfer = $driveTransfersService->findTransfer($driveTransferId);
        $isAllowed = $driveTransfer !== null && (
            $driveSpacesService->findSpaceWithRight((int)$driveTransfer->sourceDriveSpaceId, $right) !== null
            || ($right === DBDriveSpace::RIGHT_READ && $driveSpacesService->findSpaceWithRight((int)$driveTransfer->targetDriveSpaceId, $right) !== null)
        );
        if (!$isAllowed) {
            throw new NotFoundException(sprintf('Transfer %d not found.', $driveTransferId));
        }
        return $driveTransfer;
    }

    /**
     * The nodes of a transfer request, all of its source space (write right)
     *
     * @throws NotFoundException
     */
    public static function findTransferNodes(DriveNodesTransferRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveNodes
    {
        $driveNodesService = DriveServerResponses::service(DriveNodesService::class);
        $sourceDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveNodes = new DriveNodes();
        foreach (DriveNodesService::normalizeBulkNodeIds($requestDto->driveNodeIds) as $driveNodeId) {
            $driveNode = $driveNodesService->findNodeOfSpace($sourceDriveSpace, $driveNodeId);
            if ($driveNode === null) {
                throw new NotFoundException(sprintf('Drive node %d not found in space %d.', $driveNodeId, (int)$sourceDriveSpace->id));
            }
            $driveNodes->add($driveNode);
        }
        return $driveNodes;
    }

    /**
     * @throws NotFoundException
     */
    public static function findTransferTargetFolder(DriveNodesTransferRequestDto $requestDto, DriveSpace $targetDriveSpace): ?DriveNode
    {
        if ($requestDto->targetFolderNodeId === null) {
            return null;
        }
        $targetFolderNode = DriveServerResponses::service(DriveNodesService::class)->findNodeOfSpace($targetDriveSpace, $requestDto->targetFolderNodeId);
        if ($targetFolderNode === null) {
            throw new NotFoundException('Target folder not found in the target space.');
        }
        return $targetFolderNode;
    }
}

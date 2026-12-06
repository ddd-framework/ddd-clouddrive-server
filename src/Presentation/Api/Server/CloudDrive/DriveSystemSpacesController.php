<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceScopeKeysService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpacesGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceEnsureRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceEraseResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceKeyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceLimitsRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceScopeKeysRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpacesQueryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Put;
use DDD\Presentation\Base\Router\Routes\Route;

/** K. System API, spaces (docs/api.md K1-K5, K8; SYSTEM only) */
#[Route('/api/drive')]
class DriveSystemSpacesController extends DriveServiceController
{
    /** K1: find or create by `spaceKey` (unique; a transaction advisory lock on the key) */
    #[Put('/system/spaces/keys/{spaceKey}')]
    #[Summary('DriveSpace Ensure')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_SPACE)]
    public function ensureDriveSpace(DriveSpaceEnsureRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->spaceKey = $requestDto->spaceKey;
        $driveSpace->spaceKind = $requestDto->spaceKind !== '' ? $requestDto->spaceKind : 'default';
        $driveSpace->audience = strtoupper($requestDto->audience);
        $driveSpace->title = $requestDto->title !== null ? mb_substr(trim($requestDto->title), 0, 255) : null;
        $driveSpace->ownerPrincipalKey = $requestDto->ownerPrincipalKey;
        $driveSpace->quotaBytes = $requestDto->quotaBytes !== null && $requestDto->quotaBytes > 0 ? $requestDto->quotaBytes : null;
        $driveSpace->maxFileSizeBytes = $requestDto->maxFileSizeBytes !== null && $requestDto->maxFileSizeBytes > 0 ? $requestDto->maxFileSizeBytes : null;
        $driveSpace->isAudienceWriteLocked = (bool)$requestDto->isAudienceWriteLocked;
        return DriveServerResponses::buildSpaceResponse($driveSpacesService->ensureSpaceByKey($driveSpace, DriveSpaceScopeKeysService::normalizeScopeKeys($requestDto->scopeKeys))->driveSpace);
    }

    /** K2: the space of a key (404 when there is none) */
    #[Get('/system/spaces/keys/{spaceKey}')]
    #[Summary('DriveSpace By Key')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveSpaceByKey(DriveSpaceKeyRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $driveSpace = $driveSpacesService->findSpaceByKey($requestDto->spaceKey);
        if ($driveSpace === null) {
            throw new NotFoundException(sprintf('No drive space has the key "%s".', mb_substr($requestDto->spaceKey, 0, 191)));
        }
        return DriveServerResponses::buildSpaceResponse($driveSpace);
    }

    /** K3: replaces the scope keys (the anchor moved) */
    #[Put('/system/spaces/{driveSpaceId}/scopeKeys')]
    #[Summary('DriveSpace ScopeKeys Update')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_SPACE)]
    public function replaceDriveSpaceScopeKeys(DriveSpaceScopeKeysRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveSpaceScopeKeysService $driveSpaceScopeKeysService): DriveSpaceGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveSpaceScopeKeysService->replaceScopeKeys((int)$driveSpace->id, $requestDto->scopeKeys);
        return DriveServerResponses::buildSpaceResponse($driveSpace);
    }

    /** K4: quota, largest file, the audience's write lock, title */
    #[Post('/system/spaces/{driveSpaceId}/limits')]
    #[Summary('DriveSpace Limits Update')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_SPACE)]
    public function updateDriveSpaceLimits(DriveSpaceLimitsRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveSpace = $driveSpacesService->updateSpaceLimits($driveSpace, $requestDto->quotaBytes, $requestDto->maxFileSizeBytes, $requestDto->isAudienceWriteLocked, $requestDto->title);
        return DriveServerResponses::buildSpaceResponse($driveSpace);
    }

    /** K5: spaces over all spaces (rights ignored) by ids, keys, scope keys or kind, with usage */
    #[Post('/system/spaces/query')]
    #[Summary('DriveSpaces System Query')]
    #[DriveRoute(systemOnly: true)]
    public function queryAllDriveSpaces(DriveSpacesQueryRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpacesGetResponseDto
    {
        return DriveSpacesController::buildSpacesResponse(DriveSpacesController::findSpacesOfQuery($requestDto, $driveSpacesService), $driveSpacesService);
    }

    /** K8: all rows and objects of the space; writes SPACE_ERASED (kept after the rows are gone) */
    #[Post('/system/spaces/{driveSpaceId}/erase')]
    #[Summary('DriveSpace Erase')]
    #[DriveRoute(mutating: true, systemOnly: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function eraseDriveSpace(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveMaintenanceService $driveMaintenanceService): DriveSpaceEraseResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveNodeIds = array_values(array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT "id" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "driveSpaceId" = ? ORDER BY "id"',
            [(int)$driveSpace->id]
        )));
        $responseDto = new DriveSpaceEraseResponseDto();
        $responseDto->driveSpaceId = (int)$driveSpace->id;
        $responseDto->spaceKey = $driveSpace->spaceKey ?? null;
        $responseDto->driveNodeIds = $driveNodeIds;
        $responseDto->resultLines = $driveMaintenanceService->eraseSpace($driveSpace);
        return $responseDto;
    }
}

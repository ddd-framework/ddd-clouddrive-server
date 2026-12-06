<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKeyModel;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpacesGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpaceSettingsRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveSpacesQueryRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/**
 * B. Spaces (docs/api.md B1-B4). Items carry the service's default `displayName` / `groupLabel` / `displayGroup`; the
 * client replaces them with the host's and sorts.
 */
#[Route('/api/drive')]
class DriveSpacesController extends DriveServiceController
{
    public const int MAX_LISTED_SPACES = 500;

    public const int MAX_QUERIED_SPACE_IDS = 5000;

    /** B1: the readable spaces, at most 500 */
    #[Get('/spaces/list')]
    #[Summary('DriveSpaces List')]
    #[DriveRoute]
    public function listDriveSpaces(DriveSpacesService $driveSpacesService): DriveSpacesGetResponseDto
    {
        $driveSpaces = $driveSpacesService->findAll(null, self::MAX_LISTED_SPACES, false);
        return static::buildSpacesResponse($driveSpaces instanceof DriveSpaces ? $driveSpaces : new DriveSpaces(), $driveSpacesService);
    }

    /** B2: one readable space (404 otherwise) */
    #[Get('/spaces/{driveSpaceId}')]
    #[Summary('DriveSpace Details')]
    #[DriveRoute]
    public function getDriveSpace(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        return DriveServerResponses::buildSpaceResponse($driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId));
    }

    /** B3: the write lock of the audience, quota and largest file; MANAGE */
    #[Post('/spaces/{driveSpaceId}/settings')]
    #[Summary('DriveSpace Settings Update')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_SPACE)]
    public function updateDriveSpaceSettings(DriveSpaceSettingsRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_MANAGE);
        $driveSpace = $driveSpacesService->updateSpaceSettings($driveSpace, $requestDto->isAudienceWriteLocked, $requestDto->quotaBytes, $requestDto->maxFileSizeBytes);
        return DriveServerResponses::buildSpaceResponse($driveSpace);
    }

    /**
     * B4: readable spaces by ids (at most 5000), keys or kind, with usage. The read rights filter the answer; a space
     * the caller cannot read is left out. `scopeKeys` is SYSTEM only (K5): a USER answer never tells scope keys.
     */
    #[Post('/spaces/query')]
    #[Summary('DriveSpaces Query')]
    #[DriveRoute]
    public function queryDriveSpaces(DriveSpacesQueryRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpacesGetResponseDto
    {
        if ($requestDto->scopeKeys !== []) {
            throw new BadRequestException('scopeKeys is answered only in a SYSTEM call (POST /system/spaces/query).');
        }
        return static::buildSpacesResponse(static::findSpacesOfQuery($requestDto, $driveSpacesService), $driveSpacesService);
    }

    /**
     * The spaces of a query under the current rights (SYSTEM: all)
     *
     * @throws BadRequestException
     */
    public static function findSpacesOfQuery(DriveSpacesQueryRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaces
    {
        $driveSpaceIds = array_values(array_unique(array_map('intval', $requestDto->driveSpaceIds)));
        if (count($driveSpaceIds) > self::MAX_QUERIED_SPACE_IDS) {
            throw new BadRequestException(sprintf('At most %d space ids per query.', self::MAX_QUERIED_SPACE_IDS));
        }
        $scopeKeys = array_values(array_unique(array_filter(array_map(static fn (mixed $scopeKey): string => trim((string)$scopeKey), $requestDto->scopeKeys), static fn (string $scopeKey): bool => $scopeKey !== '')));
        if (count($scopeKeys) > self::MAX_QUERIED_SPACE_IDS) {
            throw new BadRequestException(sprintf('At most %d scope keys per query.', self::MAX_QUERIED_SPACE_IDS));
        }
        if ($driveSpaceIds === [] && $requestDto->spaceKeys === [] && $scopeKeys === [] && ($requestDto->spaceKind === null || $requestDto->spaceKind === '')) {
            throw new BadRequestException('Name driveSpaceIds, spaceKeys, scopeKeys or spaceKind.');
        }
        $repoClass = $driveSpacesService->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        if ($driveSpaceIds !== []) {
            $queryBuilder->andWhere("{$alias}.id IN (:driveSpaceIds)")->setParameter('driveSpaceIds', $driveSpaceIds);
        }
        if ($requestDto->spaceKeys !== []) {
            $queryBuilder->andWhere("{$alias}.spaceKey IN (:spaceKeys)")->setParameter('spaceKeys', array_values(array_map('strval', $requestDto->spaceKeys)));
        }
        if ($scopeKeys !== []) {
            $queryBuilder->andWhere(
                "{$alias}.id IN (SELECT scopeKeyRow.driveSpaceId FROM " . DBDriveSpaceScopeKeyModel::class . ' scopeKeyRow WHERE scopeKeyRow.scopeKey IN (:scopeKeys))'
            )->setParameter('scopeKeys', $scopeKeys);
        }
        if ($requestDto->spaceKind !== null && $requestDto->spaceKind !== '') {
            $queryBuilder->andWhere("{$alias}.spaceKind = :spaceKind")->setParameter('spaceKind', $requestDto->spaceKind);
        }
        $queryBuilder->orderBy("{$alias}.id", 'ASC')->setMaxResults(self::MAX_QUERIED_SPACE_IDS);
        $driveSpaces = $repoClass->find($queryBuilder, false);
        return $driveSpaces instanceof DriveSpaces ? $driveSpaces : new DriveSpaces();
    }

    public static function buildSpacesResponse(DriveSpaces $driveSpaces, DriveSpacesService $driveSpacesService): DriveSpacesGetResponseDto
    {
        $driveSpacesService->applyScopeKeysForSystem($driveSpaces);
        $responseDto = new DriveSpacesGetResponseDto();
        $responseDto->driveSpaces = $driveSpaces;
        $responseDto->items = $driveSpacesService->buildSpaceListItems($driveSpaces);
        return $responseDto;
    }
}

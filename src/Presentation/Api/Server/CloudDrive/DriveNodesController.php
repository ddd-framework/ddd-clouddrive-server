<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest as ServerDriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveTrashAcrossSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChangeEventsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveLocationResolveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveLocationResolveResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeEventsGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMetadataRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMoveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashOverviewGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashOverviewGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFolderPathRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFreeNameGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFreeNameResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveHostEventRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveHostEventResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveListChildrenGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveListCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveListSearchGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveFamilyCountsGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadersGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadersGetResponseDto;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveUploaders;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/** C. Nodes (docs/api.md C1-C18); URLs and display names in the answers are the client's */
#[Route('/api/drive')]
class DriveNodesController extends DriveServiceController
{
    /** C1: one page of a folder, or with filters / `recursive` one page of the matching nodes */
    #[Get('/spaces/{driveSpaceId}/children')]
    #[Summary('DriveNodes List')]
    #[DriveRoute]
    public function listDriveChildren(DriveListChildrenGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveNodeListQuery = static::buildDriveNodeListQuery($requestDto, max(1, min(DriveNodesService::MAX_LIST_LIMIT, $requestDto->limit ?? 100)));
        $driveNodeListQuery->folderNodeId = $requestDto->folderNodeId;
        $driveNodeListQuery->isRecursive = (bool)$requestDto->recursive;
        $driveNodeListQuery->nameQuery = $requestDto->query !== null && trim($requestDto->query) !== '' ? trim($requestDto->query) : null;
        $driveNodeListQuery->includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        return static::buildDriveNodesListResponse($driveSpace, $driveNodeListQuery, $requestDto->cursor, $driveNodesService);
    }

    /** C2: every live folder of a space, flat (a folder tree in one call) */
    #[Get('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveFolders List')]
    #[DriveRoute]
    public function listDriveFolders(DriveFoldersGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveFoldersGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        $folderNodes = $driveNodesService->findFoldersOfSpace($driveSpace, DriveNodesService::MAX_FOLDER_TREE_SIZE, $includeSystem);
        $responseDto = new DriveFoldersGetResponseDto();
        $responseDto->isTruncated = $folderNodes->count() > DriveNodesService::MAX_FOLDER_TREE_SIZE;
        $keptFolderNodes = new DriveNodes();
        foreach (array_slice($folderNodes->getElements(), 0, DriveNodesService::MAX_FOLDER_TREE_SIZE) as $folderNode) {
            $keptFolderNodes->add($folderNode);
        }
        $responseDto->items = $driveNodesService->buildListItems($keptFolderNodes, $driveSpace);
        return $responseDto;
    }

    /**
     * C3: the nodes of a space whose name contains the query; with filters or an order, one page of them. System nodes
     * by the rule of the lists ({@see resolveIncludeSystem()}).
     */
    #[Get('/spaces/{driveSpaceId}/search')]
    #[Summary('DriveNodes Search')]
    #[DriveRoute]
    public function searchDriveNodes(DriveListSearchGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService, DriveSearchService $driveSearchService): DriveNodesGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveSearchRequest = $requestDto->buildSearchRequest();
        // the filters recognised in the words apply to every path below (their words leave the query)
        $recognizedFilters = $driveSearchService->applyQueryUnderstanding($driveSearchRequest);
        $includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        $responseDto = static::buildSpaceSearchAnswer($requestDto, $driveSearchRequest, $driveSpace, $includeSystem, $driveNodesService, $driveSearchService);
        $isContentAnswer = in_array(DriveSearchRequest::FILTER_IN_CONTENT, $responseDto->supportedSearchFilters, true);
        if (!$isContentAnswer) {
            // a search by name: spelling, breadcrumbs and counters here (the content search brings its own)
            $searchedRequest = $driveSearchRequest;
            if ($responseDto->items->count() === 0 && ($driveSearchRequest->continuation ?? '') === '') {
                $correctedQuery = $driveSearchService->findSpellingCorrection($driveSearchRequest, [(int)$driveSpace->id]);
                if ($correctedQuery !== null && $driveSearchRequest->autoCorrect) {
                    $searchedRequest = clone $driveSearchRequest;
                    $searchedRequest->query = $correctedQuery;
                    $responseDto = static::buildSpaceSearchAnswer($requestDto, $searchedRequest, $driveSpace, $includeSystem, $driveNodesService, $driveSearchService);
                    DriveSearchService::setPropertyWhenKnown($responseDto, 'correctedQuery', $correctedQuery);
                    DriveSearchService::setPropertyWhenKnown($responseDto, 'originalQueryHadNoHits', true);
                } elseif ($correctedQuery !== null) {
                    DriveSearchService::setPropertyWhenKnown($responseDto, 'didYouMean', $correctedQuery);
                }
            }
            $driveNodesService->applyFolderNamesToListItems($responseDto->items);
            $driveNodeListQuery = static::buildSpaceSearchListQuery($requestDto, $searchedRequest, $includeSystem);
            if ($searchedRequest->placeCounts) {
                DriveSearchService::setPropertyWhenKnown($responseDto, 'placeCounts', $driveSearchService->countSearchPlaces($searchedRequest, $driveNodeListQuery, $driveSpace, $requestDto->inFolderId, $includeSystem));
            }
            if ($searchedRequest->facets) {
                $facetListQuery = clone $driveNodeListQuery;
                $facetListQuery->nameQuery = trim($searchedRequest->query) !== '' ? trim($searchedRequest->query) : null;
                $facetListQuery->belowFolderNodeId = $requestDto->inFolderId;
                DriveSearchService::setPropertyWhenKnown($responseDto, 'facets', $driveSearchService->findSearchFacets($searchedRequest, $facetListQuery, [(int)$driveSpace->id], $includeSystem !== false ? [(int)$driveSpace->id] : [], null));
            }
        }
        DriveSearchService::setPropertyWhenKnown($responseDto, 'recognizedFilters', $recognizedFilters);
        return $responseDto;
    }

    /**
     * The list query of a space search: the request's list parameters with the search's (understood) kinds, change
     * window and unreadable kinds
     */
    protected static function buildSpaceSearchListQuery(DriveListSearchGetRequestDto $requestDto, DriveSearchRequest $driveSearchRequest, bool $includeSystem): DriveNodeListQuery
    {
        $driveNodeListQuery = static::buildDriveNodeListQuery($requestDto, max(1, min(200, $requestDto->limit ?? 50)));
        $driveNodeListQuery->includeSystem = $includeSystem;
        $driveNodeListQuery->modifiedFrom = $driveSearchRequest->changedSince ?? $driveNodeListQuery->modifiedFrom;
        $driveNodeListQuery->modifiedTo = $driveSearchRequest->changedUntil ?? $driveNodeListQuery->modifiedTo;
        $driveNodeListQuery->timeZone = DriveSearchService::findTimeZoneOfRequest($driveSearchRequest)->getName();
        if ($driveSearchRequest->kinds !== []) {
            $driveNodeListQuery->kinds = $driveSearchRequest->kinds;
            $driveNodeListQuery->family = null;
            $driveNodeListQuery->families = [];
        }
        if (property_exists($driveSearchRequest, 'unreadable')) {
            $driveNodeListQuery->unreadableKinds = array_values(array_intersect($driveSearchRequest->unreadable, DriveNodeListQuery::UNREADABLE_KINDS));
        }
        // filters only (no words): every match, newest change first, unless the caller chose an order
        if (trim($driveSearchRequest->query) === '' && ($requestDto->orderBy ?? '') === '' && !$driveNodeListQuery->isPlainFolderListing()) {
            $driveNodeListQuery->orderBy = DriveNodeListQuery::ORDER_BY_UPDATED;
            $driveNodeListQuery->orderDirection = DriveNodeListQuery::DIRECTION_DESC;
        }
        return $driveNodeListQuery;
    }

    /**
     * The request of a space's content search (C3 with `inContent=true`): the search request narrowed to the folder of
     * `inFolderId`, with the list filters of the space search's list query, so the content path filters as the name
     * path does: the change window (also `updatedFrom` / `updatedTo` / `modifiedFrom` / `modifiedTo`), the creation
     * window, the creator (`uploadedBy`, `createdByMe`) and the origins
     */
    public static function buildSpaceContentSearchRequest(DriveListSearchGetRequestDto $requestDto, DriveSearchRequest $driveSearchRequest, DriveNodeListQuery $driveNodeListQuery): ServerDriveSearchRequest
    {
        $spaceDriveSearchRequest = ServerDriveSearchRequest::fromClientRequest($driveSearchRequest);
        $spaceDriveSearchRequest->belowFolderNodeId = $requestDto->inFolderId;
        $spaceDriveSearchRequest->changedSince = $driveNodeListQuery->modifiedFrom;
        $spaceDriveSearchRequest->changedUntil = $driveNodeListQuery->modifiedTo;
        $spaceDriveSearchRequest->createdFrom = $driveNodeListQuery->createdFrom;
        $spaceDriveSearchRequest->createdTo = $driveNodeListQuery->createdTo;
        $spaceDriveSearchRequest->uploadedByPrincipalKey = $driveNodeListQuery->uploadedByPrincipalKey;
        $spaceDriveSearchRequest->createdByMe = (bool)$requestDto->createdByMe;
        $spaceDriveSearchRequest->origins = $driveNodeListQuery->origins;
        $spaceDriveSearchRequest->deadlineMilliseconds = $requestDto->deadlineMilliseconds;
        return $spaceDriveSearchRequest;
    }

    /** One answer of a space search (C3) for a search request whose filters were recognised already */
    protected static function buildSpaceSearchAnswer(DriveListSearchGetRequestDto $requestDto, DriveSearchRequest $driveSearchRequest, DriveSpace $driveSpace, bool $includeSystem, DriveNodesService $driveNodesService, DriveSearchService $driveSearchService): DriveNodesGetResponseDto
    {
        $query = $driveSearchRequest->query;
        $driveNodeListQuery = static::buildSpaceSearchListQuery($requestDto, $driveSearchRequest, $includeSystem);
        $supportedSearchFilters = array_values(array_unique([...DriveNodeListQuery::SEARCH_FILTERS, ...DriveSearchRequest::OWN_SPACE_FILTERS, ...ServerDriveSearchRequest::SERVER_FILTERS]));
        if ($driveSearchRequest->inContent === true && trim($query) !== '' && DriveContentIndexSettings::fromConfig()->isActive()) {
            // the content search of this one space: the search over spaces, narrowed to it (same fusion and checks)
            // and to the folder's subtree when `inFolderId` names one
            $spaceDriveSearchRequest = static::buildSpaceContentSearchRequest($requestDto, $driveSearchRequest, $driveNodeListQuery);
            $driveSearchResult = $driveSearchService->searchReadableSpaces($spaceDriveSearchRequest, [(int)$driveSpace->id], $includeSystem, $driveSpace);
            if (!in_array(DriveSearchRequest::FILTER_IN_CONTENT, $driveSearchResult->unsupportedFilters, true)) {
                $responseDto = new DriveNodesGetResponseDto();
                $responseDto->items = $driveSearchResult->items;
                $responseDto->driveNodes = static::findNodesOfItemsInItemOrder((int)$driveSpace->id, $driveSearchResult->items, $includeSystem !== false, $driveNodesService);
                $responseDto->nextContinuation = $driveSearchResult->nextContinuation;
                $responseDto->supportedSearchFilters = array_values(array_unique([...$supportedSearchFilters, DriveSearchRequest::FILTER_IN_CONTENT]));
                $responseDto->unsupportedFilters = $driveSearchResult->unsupportedFilters;
                static::copyContentSearchFlags($driveSearchResult, $responseDto);
                DriveSearchService::setPropertyWhenKnown($responseDto, 'scope', DriveSearchService::buildSearchScope($driveSpace, $requestDto->inFolderId));
                return $responseDto;
            }
        }
        if ($driveNodeListQuery->isPlainFolderListing()) {
            $responseDto = new DriveNodesGetResponseDto();
            $responseDto->driveNodes = $driveNodesService->searchNodesByName([(int)$driveSpace->id], $query, $requestDto->limit ?? 50, $includeSystem);
            $responseDto->items = $driveNodesService->buildListItems($responseDto->driveNodes, $driveSpace);
            $responseDto->supportedSearchFilters = $supportedSearchFilters;
            $responseDto->unsupportedFilters = $driveSearchService->findUnsupportedFilters($driveSearchRequest);
            DriveSearchService::setPropertyWhenKnown($responseDto, 'scope', DriveSearchService::buildSearchScope($driveSpace, null));
            return $responseDto;
        }
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = $query !== '' ? $query : null;
        $responseDto = static::buildDriveNodesListResponse($driveSpace, $driveNodeListQuery, $driveSearchRequest->continuation, $driveNodesService);
        if (trim($query) === '' && $driveNodeListQuery->orderBy === DriveNodeListQuery::ORDER_BY_UPDATED) {
            DriveSearchService::setPropertyWhenKnown($responseDto, 'orderedBy', DriveSearchService::ORDERED_BY_MODIFIED);
        }
        $responseDto->nextContinuation = $responseDto->nextCursor;
        $responseDto->supportedSearchFilters = $supportedSearchFilters;
        $responseDto->unsupportedFilters = $driveSearchService->findUnsupportedFilters($driveSearchRequest);
        DriveSearchService::setPropertyWhenKnown($responseDto, 'scope', DriveSearchService::buildSearchScope($driveSpace, $requestDto->inFolderId));
        return $responseDto;
    }

    /**
     * C4: one search over every readable space (or those of `spaceIds`), files first; at most 500 spaces (`isCut`).
     * System nodes by the rule of the lists, per space: not given, only in the spaces the caller manages.
     */
    #[Get('/search')]
    #[Summary('DriveNodes Search Across Spaces')]
    #[DriveRoute]
    public function searchDriveNodesAcrossSpaces(DriveListCrossSpaceSearchGetRequestDto $requestDto, DriveSearchService $driveSearchService): DriveCrossSpaceSearchGetResponseDto
    {
        $driveSearchResult = $driveSearchService->searchReadableSpaces($requestDto->buildSearchRequest(), $requestDto->getSpaceIds(), $requestDto->includeSystem);
        $responseDto = new DriveCrossSpaceSearchGetResponseDto();
        $responseDto->items = $driveSearchResult->items;
        $responseDto->nextContinuation = $driveSearchResult->nextContinuation;
        $responseDto->supportedSearchFilters = $driveSearchResult->supportedSearchFilters;
        $responseDto->unsupportedFilters = $driveSearchResult->unsupportedFilters;
        $responseDto->isCut = $driveSearchResult->isCut;
        static::copyContentSearchFlags($driveSearchResult, $responseDto);
        DriveSearchService::setPropertyWhenKnown($responseDto, 'scope', DriveSearchService::buildSearchScope(null, null, $requestDto->getSpaceIds()));
        return $responseDto;
    }

    /**
     * The content search's flags of a result on an answer (when the installed client knows them); the result's
     * `isMeaningSkipped` is answered as `meaningSkipped`
     */
    protected static function copyContentSearchFlags(DriveSearchResult $driveSearchResult, object $responseDto): void
    {
        $answerNamesByResultName = ['isContentSearchAvailable' => 'isContentSearchAvailable', 'isMeaningSearchAvailable' => 'isMeaningSearchAvailable', 'isMeaningSkipped' => 'meaningSkipped', 'meaningSkippedReason' => 'meaningSkippedReason', 'isQualityCutApplied' => 'isQualityCutApplied', 'belowCutCount' => 'belowCutCount', 'unreadableFileCount' => 'unreadableFileCount',
            'unreadableFiles' => 'unreadableFiles', 'isMeaningUncertain' => 'isMeaningUncertain', 'didYouMean' => 'didYouMean', 'correctedQuery' => 'correctedQuery', 'originalQueryHadNoHits' => 'originalQueryHadNoHits',
            'recognizedFilters' => 'recognizedFilters', 'placeCounts' => 'placeCounts', 'facets' => 'facets', 'skippedStages' => 'skippedStages', 'searchTimings' => 'searchTimings',
            'orderedBy' => 'orderedBy', 'bestMeaningSimilarity' => 'bestMeaningSimilarity', 'meaningSimilarityAtRank5' => 'meaningSimilarityAtRank5',
            'meaningPendingFileCount' => 'meaningPendingFileCount', 'contentIndexPendingFileCount' => 'contentIndexPendingFileCount', 'contentWordsPendingFileCount' => 'contentWordsPendingFileCount'];
        foreach ($answerNamesByResultName as $resultName => $answerName) {
            if (property_exists($driveSearchResult, $resultName)) {
                DriveSearchService::setPropertyWhenKnown($responseDto, $answerName, $driveSearchResult->{$resultName});
            }
        }
    }

    /** C5: one page of a space's trash, most recently trashed first */
    #[Get('/spaces/{driveSpaceId}/trash')]
    #[Summary('DriveNodes Trash List')]
    #[DriveRoute]
    public function listDriveTrash(DriveTrashGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodesGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $limit = max(1, min(DriveNodesService::MAX_LIST_LIMIT, $requestDto->limit ?? 100));
        $offset = DriveNodesService::parseOffsetCursor($requestDto->cursor) ?? 0;
        $responseDto = new DriveNodesGetResponseDto();
        $responseDto->driveNodes = $driveNodesService->findTrashedNodes($driveSpace, $offset, $limit);
        $responseDto->items = $driveNodesService->buildListItems($responseDto->driveNodes, $driveSpace);
        $responseDto->nextCursor = $responseDto->driveNodes->count() >= $limit ? DriveNodesService::buildOffsetCursor($offset + $limit) : null;
        return $responseDto;
    }

    /**
     * C20: the trash over every readable space (or those of `spaceIds`): files, folders and older versions trashed on
     * their own, most recently trashed first, keyset pages (`nextCursor` only when a next entry exists); `driveSpaceId`
     * narrows the entries to one space, the areas (count, rights, retention) stay those of every space asked about.
     * Space rights and audience as C5 and D8; more than `MAX_SPACES` readable spaces: `isCut`.
     */
    #[Get('/trash')]
    #[Summary('DriveTrash Across Spaces')]
    #[DriveRoute]
    public function listDriveTrashAcrossSpaces(DriveTrashOverviewGetRequestDto $requestDto, DriveTrashAcrossSpacesService $driveTrashAcrossSpacesService): DriveTrashOverviewGetResponseDto
    {
        $driveTrashCoveredSpaces = $driveTrashAcrossSpacesService->findCoveredSpaces($requestDto->getSpaceIds());
        $coveredSpaces = $driveTrashCoveredSpaces->driveSpaces;
        $limit = DriveTrashAcrossSpacesService::normalizeLimit($requestDto->limit);
        $after = DriveTrashAcrossSpacesService::parseKeysetCursor($requestDto->cursor);
        $entrySpaceIds = [];
        foreach ($coveredSpaces->getElements() as $driveSpace) {
            if ($requestDto->driveSpaceId === null || (int)$driveSpace->id === $requestDto->driveSpaceId) {
                $entrySpaceIds[] = (int)$driveSpace->id;
            }
        }
        $responseDto = new DriveTrashOverviewGetResponseDto();
        $responseDto->includesVersions = true;
        $responseDto->isCut = $driveTrashCoveredSpaces->isCut;
        $responseDto->areas = $driveTrashAcrossSpacesService->buildAreas($coveredSpaces);
        $driveTrashEntriesPage = $driveTrashAcrossSpacesService->findEntries($responseDto->areas, $coveredSpaces, $entrySpaceIds, $after, $limit);
        $responseDto->entries = $driveTrashEntriesPage->driveTrashEntries;
        $responseDto->nextCursor = $driveTrashEntriesPage->nextCursor;
        return $responseDto;
    }

    /** C6: where a pasted location points; `adminLink` stays empty (the client builds it) */
    #[Get('/spaces/{driveSpaceId}/resolve')]
    #[Summary('DriveLocation Resolve')]
    #[DriveRoute]
    public function resolveDriveLocation(DriveLocationResolveRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveLocationResolveResponseDto
    {
        $requestedDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveLocationResolution = $driveNodesService->resolveLocation($requestedDriveSpace, $requestDto->path);
        $driveSpace = $driveLocationResolution->driveSpace ?? $requestedDriveSpace;
        $driveNode = $driveLocationResolution->driveNode;
        $responseDto = new DriveLocationResolveResponseDto();
        $responseDto->driveSpaceId = (int)$driveSpace->id;
        $responseDto->path = $driveLocationResolution->path;
        if ($driveNode !== null) {
            $responseDto->item = $driveNodesService->buildListItemOfNode($driveNode, $driveSpace);
            $responseDto->ancestors = $driveNodesService->buildListItems($driveNodesService->findAncestors($driveNode), $driveSpace);
        }
        return $responseDto;
    }

    /** C7: one node with its path, ancestors and versions */
    #[Get('/nodes/{driveNodeId}')]
    #[Summary('DriveNode Details')]
    #[DriveRoute]
    public function getDriveNode(DriveNodeGetRequestDto $requestDto, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        return DriveServerResponses::buildNodeResponse($this->requireDriveNode($requestDto->driveNodeId, $driveNodesService));
    }

    /** C8: a new folder */
    #[Post('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveFolder Creation')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function createDriveFolder(DriveFolderCreateRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $parentNode = $requestDto->parentNodeId !== null
            ? $driveNodesService->findNodeOfSpace($driveSpace, $requestDto->parentNodeId)
            : $driveNodesService->findRootNode($driveSpace);
        if ($parentNode === null || !$parentNode->isFolder()) {
            throw new NotFoundException('Parent folder not found.');
        }
        return DriveServerResponses::buildNodeResponse($driveNodesService->createFolder($driveSpace, $parentNode, trim($requestDto->name)));
    }

    /** C9: a folder path found or created with every missing parent (400 deeper than 64) */
    #[Post('/spaces/{driveSpaceId}/folderPaths')]
    #[Summary('DriveFolderPath Find Or Create')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function findOrCreateDriveFolderPath(DriveFolderPathRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $path = trim($requestDto->path, " \t\n\r\0\x0B/");
        if (count(array_filter(explode('/', $path), 'strlen')) > DriveNodesService::MAX_PATH_DEPTH) {
            throw new BadRequestException(sprintf('A folder path is at most %d folders deep.', DriveNodesService::MAX_PATH_DEPTH));
        }
        return DriveServerResponses::buildNodeResponse($driveNodesService->findOrCreateFolderPath($driveSpace, $path));
    }

    /** C10: moves and/or renames a node inside its space */
    #[Post('/nodes/{driveNodeId}/move')]
    #[Summary('DriveNode Move')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function moveDriveNode(DriveNodeMoveRequestDto $requestDto, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $targetFolderNode = $requestDto->targetFolderNodeId !== null ? $this->requireDriveNode($requestDto->targetFolderNodeId, $driveNodesService) : null;
        return DriveServerResponses::buildNodeResponse($driveNodesService->moveNode($driveNode, $targetFolderNode, $requestDto->name !== null ? trim($requestDto->name) : null));
    }

    /** C11: replaces tags and/or the description */
    #[Post('/nodes/{driveNodeId}/metadata')]
    #[Summary('DriveNode Metadata Update')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function updateDriveNodeMetadata(DriveNodeMetadataRequestDto $requestDto, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        return DriveServerResponses::buildNodeResponse($driveNodesService->updateMetadata($driveNode, $requestDto->tags !== null ? array_map('strval', $requestDto->tags) : null, $requestDto->description));
    }

    /** C12: moves a node to the trash (409 `NODE_LOCKED_BY_TRANSFER` while a transfer holds it) */
    #[Post('/nodes/{driveNodeId}/trash')]
    #[Summary('DriveNode Trash')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function trashDriveNode(DriveNodeGetRequestDto $requestDto, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        return DriveServerResponses::buildNodeResponse($driveNodesService->trashNode($this->requireDriveNode($requestDto->driveNodeId, $driveNodesService)));
    }

    /** C13: restores a trashed node */
    #[Post('/nodes/{driveNodeId}/restore')]
    #[Summary('DriveNode Restore')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_NODE)]
    public function restoreDriveNode(DriveNodeGetRequestDto $requestDto, DriveNodesService $driveNodesService): DriveNodeGetResponseDto
    {
        return DriveServerResponses::buildNodeResponse($driveNodesService->restoreNode($this->requireDriveNode($requestDto->driveNodeId, $driveNodesService)));
    }

    /** C14: the newest history entries; principal keys only (the client fills the names) */
    #[Get('/nodes/{driveNodeId}/events')]
    #[Summary('DriveNode History')]
    #[DriveRoute]
    public function listDriveNodeEvents(DriveNodeEventsGetRequestDto $requestDto, DriveNodesService $driveNodesService, DriveChangesService $driveChangesService): DriveChangeEventsGetResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $eventTypes = null;
        if ($requestDto->eventTypes !== null && trim($requestDto->eventTypes) !== '') {
            $eventTypes = array_values(array_filter(array_map('trim', explode(',', strtoupper($requestDto->eventTypes))), 'strlen'));
        }
        $eventGroup = $requestDto->eventGroup !== null && trim($requestDto->eventGroup) !== '' ? strtolower(trim($requestDto->eventGroup)) : null;
        $responseDto = new DriveChangeEventsGetResponseDto();
        $responseDto->items = $driveChangesService->buildNodeHistory($driveNode, $requestDto->limit ?? DriveChangesService::DEFAULT_NODE_HISTORY_LIMIT, $eventTypes, $eventGroup);
        return $responseDto;
    }

    /** C15: an event of the application on a readable node (400 when the type is one of the drive's) */
    #[Post('/nodes/{driveNodeId}/hostEvents')]
    #[Summary('DriveNode Host Event')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function recordDriveHostEvent(DriveHostEventRequestDto $requestDto, DriveNodesService $driveNodesService, DriveChangesService $driveChangesService): DriveHostEventResponseDto
    {
        $driveNode = $this->requireDriveNode($requestDto->driveNodeId, $driveNodesService);
        $eventType = strtoupper(trim($requestDto->eventType));
        $responseDto = new DriveHostEventResponseDto();
        if ($driveChangesService->recordHostEvent($driveNode, $eventType, $requestDto->detail) !== null) {
            $responseDto->item = $driveChangesService->buildNodeHistory($driveNode, 1, [$eventType])->first();
        }
        return $responseDto;
    }

    /** C16: file cards for references (`drive/<id>`); URLs and the admin link stay empty, the client mints them */
    #[Post('/cards')]
    #[Summary('DriveFile Cards')]
    #[DriveRoute]
    public function findDriveFileCards(DriveFileCardsRequestDto $requestDto, DriveContentGrantsService $driveContentGrantsService): DriveFileCardsResponseDto
    {
        if (count($requestDto->references) > 100) {
            throw new BadRequestException('At most 100 references.');
        }
        $responseDto = new DriveFileCardsResponseDto();
        $responseDto->cards = $driveContentGrantsService->findFileCards(array_map('strval', $requestDto->references));
        return $responseDto;
    }

    /** C17: the name, or `name (2).ext` … when it is taken in the folder */
    #[Get('/nodes/{folderNodeId}/freeName')]
    #[Summary('DriveFolder Free Name')]
    #[DriveRoute]
    public function findDriveFreeName(DriveFreeNameGetRequestDto $requestDto, DriveNodesService $driveNodesService): DriveFreeNameResponseDto
    {
        $folderNode = $this->requireDriveNode($requestDto->folderNodeId, $driveNodesService);
        if (!$folderNode->isFolder()) {
            throw new BadRequestException('The node is no folder.');
        }
        DriveNodesService::requireNameWithoutUnsafeCharacters(trim($requestDto->name));
        $invalidNameReason = DriveNode::findInvalidNameReason(trim($requestDto->name));
        if ($invalidNameReason !== null) {
            throw new BadRequestException(sprintf('"%s": %s.', $requestDto->name, $invalidNameReason));
        }
        $responseDto = new DriveFreeNameResponseDto();
        $responseDto->name = $driveNodesService->findFreeName($folderNode, trim($requestDto->name));
        return $responseDto;
    }

    /** C18: who created the live nodes of a space or folder (principal keys and counts; the client fills `name`) */
    #[Get('/spaces/{driveSpaceId}/uploaders')]
    #[Summary('DriveUploaders List')]
    #[DriveRoute]
    public function listDriveUploaders(DriveUploadersGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveUploadersGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        $driveUploaders = $driveNodesService->findUploaders($driveSpace, $requestDto->folderNodeId, (bool)$requestDto->recursive, $includeSystem);
        $responseDto = new DriveUploadersGetResponseDto();
        $responseDto->isTruncated = $driveUploaders->count() > DriveNodesService::MAX_UPLOADERS;
        $responseDto->items = new DriveUploaders();
        foreach (array_slice($driveUploaders->getElements(), 0, DriveNodesService::MAX_UPLOADERS) as $driveUploader) {
            $responseDto->items->add($driveUploader);
        }
        return $responseDto;
    }

    /**
     * C19: how many files of each family the list of C1's parameters holds under every filter except `family` /
     * `families` (order, cursor and limit are ignored), plus its files and folders: the numbers of a type filter
     */
    #[Get('/spaces/{driveSpaceId}/familyCounts')]
    #[Summary('DriveFamilyCounts Get')]
    #[DriveRoute]
    public function getDriveFamilyCounts(DriveListChildrenGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveNodesService $driveNodesService): DriveFamilyCountsGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId);
        $driveNodeListQuery = static::buildDriveNodeListQuery($requestDto, 1);
        $driveNodeListQuery->folderNodeId = $requestDto->folderNodeId;
        $driveNodeListQuery->isRecursive = (bool)$requestDto->recursive;
        $driveNodeListQuery->nameQuery = $requestDto->query !== null && trim($requestDto->query) !== '' ? trim($requestDto->query) : null;
        $driveNodeListQuery->includeSystem = static::resolveIncludeSystem($requestDto->includeSystem, $driveSpacesService, $driveSpace);
        $driveFamilyCounts = $driveNodesService->findFamilyCounts($driveSpace, $driveNodeListQuery);
        $responseDto = new DriveFamilyCountsGetResponseDto();
        $responseDto->items = $driveFamilyCounts;
        $responseDto->fileCount = $driveFamilyCounts->getFileCount();
        $responseDto->folderCount = $driveFamilyCounts->getFolderCount();
        return $responseDto;
    }

    /**
     * The list query of a request's filters; `createdByMe` = the context's principal, `uploadedBy` any principal key
     *
     * @throws BadRequestException
     */
    public static function buildDriveNodeListQuery(DriveListChildrenGetRequestDto|DriveListSearchGetRequestDto $requestDto, int $limit): DriveNodeListQuery
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->limit = $limit;
        $driveNodeListQuery->family = $requestDto->family !== null && trim($requestDto->family) !== '' ? strtoupper(trim($requestDto->family)) : null;
        $driveNodeListQuery->families = static::parseDriveListValues($requestDto->families, true);
        $driveNodeListQuery->createdFrom = static::parseDriveListDate($requestDto->createdFrom, 'createdFrom');
        $driveNodeListQuery->createdTo = static::parseDriveListDate($requestDto->createdTo, 'createdTo');
        $driveNodeListQuery->modifiedFrom = static::parseDriveListDate($requestDto->updatedFrom, 'updatedFrom');
        $driveNodeListQuery->modifiedTo = static::parseDriveListDate($requestDto->updatedTo, 'updatedTo');
        if ($requestDto->createdByMe) {
            $driveNodeListQuery->createdByPrincipalKey = DriveCallContextService::instance()->getClaims()->principalKey ?? '';
        }
        $driveNodeListQuery->uploadedByPrincipalKey = $requestDto->uploadedBy !== null && trim($requestDto->uploadedBy) !== '' ? trim($requestDto->uploadedBy) : null;
        $driveNodeListQuery->uploaderOrder = static::parseDriveListValues($requestDto->uploaderOrder, false);
        $driveNodeListQuery->origins = static::parseDriveListValues($requestDto->origin, true);
        $unknownOrigins = array_values(array_diff($driveNodeListQuery->origins, DriveNodeListQuery::ORIGINS));
        if ($unknownOrigins !== []) {
            throw new BadRequestException(sprintf('Unknown origin "%s"; one of %s.', $unknownOrigins[0], implode(', ', DriveNodeListQuery::ORIGINS)));
        }
        if ($requestDto->orderBy !== null && $requestDto->orderBy !== '') {
            $driveNodeListQuery->orderBy = strtolower($requestDto->orderBy);
        }
        if ($requestDto->driveNodeIds !== null && trim($requestDto->driveNodeIds) !== '') {
            $driveNodeIds = [];
            foreach (explode(',', $requestDto->driveNodeIds) as $driveNodeIdText) {
                if (!ctype_digit(trim($driveNodeIdText))) {
                    throw new BadRequestException('driveNodeIds are node ids separated by commas.');
                }
                $driveNodeIds[] = (int)trim($driveNodeIdText);
            }
            if (count($driveNodeIds) > DriveNodeListQuery::MAX_NODE_IDS) {
                throw new BadRequestException(sprintf('At most %d driveNodeIds.', DriveNodeListQuery::MAX_NODE_IDS));
            }
            $driveNodeListQuery->driveNodeIds = array_values(array_unique($driveNodeIds));
        }
        if ($requestDto instanceof DriveListSearchGetRequestDto) {
            $driveNodeListQuery->modifiedFrom = static::parseDriveListDate($requestDto->modifiedFrom, 'modifiedFrom') ?? $driveNodeListQuery->modifiedFrom;
            $driveNodeListQuery->modifiedTo = static::parseDriveListDate($requestDto->modifiedTo, 'modifiedTo') ?? $driveNodeListQuery->modifiedTo;
            $driveNodeListQuery->minSizeBytes = $requestDto->minSizeBytes;
            $driveNodeListQuery->maxSizeBytes = $requestDto->maxSizeBytes;
            $driveNodeListQuery->belowFolderNodeId = $requestDto->inFolderId;
        }
        if ($requestDto->orderDirection !== null && $requestDto->orderDirection !== '') {
            $orderDirection = strtolower($requestDto->orderDirection);
            if (!in_array($orderDirection, [DriveNodeListQuery::DIRECTION_ASC, DriveNodeListQuery::DIRECTION_DESC], true)) {
                throw new BadRequestException('orderDirection is asc or desc.');
            }
            $driveNodeListQuery->orderDirection = $orderDirection;
        }
        if (count($driveNodeListQuery->uploaderOrder) > DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS) {
            throw new BadRequestException(sprintf('At most %d principal keys in uploaderOrder.', DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS));
        }
        return $driveNodeListQuery;
    }

    /**
     * The values of a comma list without blanks and repeats (`PDF,CODE`), upper case when `$upperCase`
     *
     * @return string[]
     */
    public static function parseDriveListValues(?string $commaList, bool $upperCase): array
    {
        if ($commaList === null || trim($commaList) === '') {
            return [];
        }
        $values = [];
        foreach (explode(',', $commaList) as $value) {
            $value = trim($value);
            if ($value !== '') {
                $values[] = $upperCase ? strtoupper($value) : $value;
            }
        }
        return array_values(array_unique($values));
    }

    /**
     * @throws BadRequestException
     */
    public static function parseDriveListDate(?string $dateString, string $parameterName): ?Date
    {
        if ($dateString === null || trim($dateString) === '') {
            return null;
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($dateString)) === 1 ? Date::fromString(trim($dateString)) : false;
        if (!$date instanceof Date) {
            throw new BadRequestException(sprintf('%s is a day as Y-m-d.', $parameterName));
        }
        return $date;
    }

    /**
     * The nodes of a content search's items, in the items' order (the space search answers `driveNodes` beside its
     * items; a client that builds on nodes, the agent's findFiles, reads the hits there). One query by ids; an item
     * whose node is no longer live is left out.
     */
    public static function findNodesOfItemsInItemOrder(int $driveSpaceId, DriveNodeListItems $driveNodeListItems, bool $includeSystem, DriveNodesService $driveNodesService): DriveNodes
    {
        $driveNodeIds = [];
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            $driveNodeIds[] = (int)$driveNodeListItem->id;
        }
        $orderedNodes = new DriveNodes();
        if ($driveNodeIds === []) {
            return $orderedNodes;
        }
        $nodeListQuery = new DriveNodeListQuery();
        $nodeListQuery->isRecursive = true;
        $nodeListQuery->driveNodeIds = array_slice(array_values(array_unique($driveNodeIds)), 0, DriveNodeListQuery::MAX_NODE_IDS);
        $nodeListQuery->limit = count($nodeListQuery->driveNodeIds);
        $nodesById = [];
        foreach ($driveNodesService->findNodesOfSpacesByListQuery([$driveSpaceId], $nodeListQuery, $includeSystem ? [$driveSpaceId] : [])->getElements() as $driveNode) {
            $nodesById[(int)$driveNode->id] = $driveNode;
        }
        foreach ($driveNodeIds as $driveNodeId) {
            if (isset($nodesById[$driveNodeId])) {
                $driveNode = $nodesById[$driveNodeId];
                $orderedNodes->add($driveNode);
            }
        }
        return $orderedNodes;
    }

    /**
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public static function buildDriveNodesListResponse(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery, ?string $cursor, DriveNodesService $driveNodesService): DriveNodesGetResponseDto
    {
        $responseDto = new DriveNodesGetResponseDto();
        $responseDto->driveNodes = $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery, $cursor);
        $responseDto->items = $driveNodesService->buildListItems($responseDto->driveNodes, $driveSpace);
        $responseDto->approximateTotalCount = $driveNodesService->findApproximateTotalCount($driveSpace, $driveNodeListQuery);
        $pageSize = $responseDto->driveNodes->count();
        if ($pageSize < $driveNodeListQuery->limit) {
            return $responseDto;
        }
        if ($driveNodeListQuery->isPlainFolderListing()) {
            $lastNode = array_values($responseDto->driveNodes->getElements())[$pageSize - 1];
            $responseDto->nextCursor = DriveNodesService::buildListCursor($lastNode);
        } else {
            $responseDto->nextCursor = DriveNodesService::buildOffsetCursor((DriveNodesService::parseOffsetCursor($cursor) ?? $driveNodeListQuery->offset) + $pageSize);
        }
        return $responseDto;
    }
}

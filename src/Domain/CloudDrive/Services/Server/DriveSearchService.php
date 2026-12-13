<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest as ServerDriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * A person's search over our own spaces at once (the file manager's "search in every place"): every space the caller
 * reads by the drive's space rights ({@see \DDD\Domain\CloudDrive\Repo\DB\Spaces\DBDriveSpace::applyRightsToSpaceQuery()},
 * with the caller's audience), external spaces never (they are searched one by one through their connection). One
 * query over all those spaces ({@see DriveNodesService::findNodesOfSpacesByListQuery()}), offset pages. Our spaces
 * have no content search: `inContent` true is answered as an unsupported filter, never dropped silently.
 */
class DriveSearchService extends Service
{
    /** @var int The most spaces one search covers; more readable spaces mark the answer as cut */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /**
     * One page of hits in every readable space of ours (or only in those of `$onlySpaceIds` the caller reads; an id
     * the caller does not read yields no hit), files first, each with its space. System nodes (`work/`, `.agent/`) by
     * `$includeSystem` as the lists take it: true everywhere, false nowhere, null only in the spaces the caller manages
     * ({@see findSpaceIdsShowingSystemNodes()}).
     *
     * @param int[] $onlySpaceIds
     * @throws BadRequestException no words and no filter, a bad continuation or size
     */
    public function searchReadableSpaces(DriveSearchRequest $driveSearchRequest, array $onlySpaceIds = [], ?bool $includeSystem = null): DriveSearchResult
    {
        $driveSearchRequest->requireValidSizes();
        if (trim($driveSearchRequest->query) === '' && !$driveSearchRequest->hasFilters()) {
            throw new BadRequestException('A search needs words or a filter.');
        }
        $offset = static::parseContinuation($driveSearchRequest->continuation);
        $limit = max(1, min(static::MAX_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_LIMIT));
        $driveSearchResult = new DriveSearchResult();
        $driveSearchResult->supportedSearchFilters = DriveSearchRequest::OWN_SPACE_FILTERS;
        $driveSearchResult->unsupportedFilters = $this->findUnsupportedFilters($driveSearchRequest);
        $readableSpaces = $this->findReadableSpaces();
        $driveSearchResult->isCut = $readableSpaces->count() > static::MAX_SPACES;
        $searchedSpaces = $this->selectSearchedSpaces($readableSpaces, $onlySpaceIds);
        if ($searchedSpaces->count() === 0 || $driveSearchRequest->asksOnlyProviderKinds()) {
            return $driveSearchResult;
        }
        $driveNodeListQuery = $this->buildListQuery($driveSearchRequest);
        $driveNodeListQuery->offset = $offset;
        $driveNodeListQuery->limit = $limit;
        $searchedSpaceIds = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            $searchedSpaceIds[] = (int)$driveSpace->id;
        }
        $foundNodes = $this->getDriveNodesService()->findNodesOfSpacesByListQuery(
            $searchedSpaceIds,
            $driveNodeListQuery,
            $this->findSpaceIdsShowingSystemNodes($searchedSpaces, $includeSystem)
        );
        $driveSearchResult->items = $this->withoutHitsOutsideSearchedSpaces($this->buildListItemsOfSpaces($foundNodes, $searchedSpaces), $searchedSpaces);
        if ($foundNodes->count() >= $limit) {
            $driveSearchResult->nextContinuation = (string)($offset + $limit);
        }
        return $driveSearchResult;
    }

    /**
     * The searched spaces whose system nodes the search shows: every one for true, none for false; not given, those
     * the caller has MANAGE on (the rule of the lists, `DriveServiceController::resolveIncludeSystem()`)
     *
     * @return int[]
     */
    public function findSpaceIdsShowingSystemNodes(DriveSpaces $searchedSpaces, ?bool $includeSystem): array
    {
        if ($includeSystem === false) {
            return [];
        }
        $searchedSpaceIds = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            $searchedSpaceIds[] = (int)$driveSpace->id;
        }
        if ($includeSystem === true) {
            return $searchedSpaceIds;
        }
        return $this->getDriveSpacesService()->findSpaceIdsWithRight($searchedSpaceIds, DBDriveSpace::RIGHT_MANAGE);
    }

    /**
     * The filters of the request that a search of our spaces does not apply: `inContent` true (no content search).
     *
     * @return string[]
     */
    public function findUnsupportedFilters(DriveSearchRequest $driveSearchRequest): array
    {
        return $driveSearchRequest->inContent === true ? [DriveSearchRequest::FILTER_IN_CONTENT] : [];
    }

    /** The list query of a request: the whole space, the words of the name, kinds, change window, size range, origins */
    public function buildListQuery(DriveSearchRequest $driveSearchRequest): DriveNodeListQuery
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = trim($driveSearchRequest->query) !== '' ? $driveSearchRequest->query : null;
        $driveNodeListQuery->kinds = $driveSearchRequest->kinds;
        $driveNodeListQuery->modifiedFrom = $driveSearchRequest->changedSince;
        $driveNodeListQuery->modifiedTo = $driveSearchRequest->changedUntil;
        $driveNodeListQuery->minSizeBytes = $driveSearchRequest->minSizeBytes;
        $driveNodeListQuery->maxSizeBytes = $driveSearchRequest->maxSizeBytes;
        if ($driveSearchRequest instanceof ServerDriveSearchRequest) {
            $driveNodeListQuery->origins = $driveSearchRequest->origins;
        }
        return $driveNodeListQuery;
    }

    /**
     * The spaces of ours the caller reads: the drive's space rights decide (external spaces are left out by them
     * already, and once more here). One more than {@see MAX_SPACES} is read to tell a cut answer.
     */
    protected function findReadableSpaces(): DriveSpaces
    {
        $readableSpaces = $this->getDriveSpacesService()->findAll(null, static::MAX_SPACES + 1, false);
        return $readableSpaces instanceof DriveSpaces ? $readableSpaces : new DriveSpaces();
    }

    /**
     * The readable spaces a search covers: at most {@see MAX_SPACES}, never an external one, only those of
     * `$onlySpaceIds` when it names some.
     *
     * @param int[] $onlySpaceIds
     */
    protected function selectSearchedSpaces(DriveSpaces $readableSpaces, array $onlySpaceIds): DriveSpaces
    {
        $searchedSpaces = new DriveSpaces();
        foreach (array_slice(array_values($readableSpaces->getElements()), 0, static::MAX_SPACES) as $driveSpace) {
            if (!$driveSpace instanceof DriveSpace || $driveSpace->isExternal()) {
                continue;
            }
            if ($onlySpaceIds !== [] && !in_array((int)$driveSpace->id, $onlySpaceIds, true)) {
                continue;
            }
            $searchedSpaces->add($driveSpace);
        }
        return $searchedSpaces;
    }

    /**
     * The last guard of the answer, for every audience and the partner audience (SHARED) above all: a hit stays only
     * when its space is one of the searched spaces and none of them is external. An external place (a connected drive)
     * never reaches this answer, neither as a hit nor by its name, whatever a query or a space list handed in.
     */
    protected function withoutHitsOutsideSearchedSpaces(DriveNodeListItems $driveNodeListItems, DriveSpaces $searchedSpaces): DriveNodeListItems
    {
        $allowedSpaceIds = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            if ($driveSpace instanceof DriveSpace && !$driveSpace->isExternal()) {
                $allowedSpaceIds[(int)$driveSpace->id] = true;
            }
        }
        $guardedListItems = new DriveNodeListItems();
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            if (isset($allowedSpaceIds[(int)$driveNodeListItem->driveSpaceId])) {
                $guardedListItems->add($driveNodeListItem);
            }
        }
        return $guardedListItems;
    }

    /** The hits as a file manager draws them, in the order of the search, each built with its own space */
    protected function buildListItemsOfSpaces(DriveNodes $foundNodes, DriveSpaces $searchedSpaces): DriveNodeListItems
    {
        $driveNodesService = $this->getDriveNodesService();
        $nodesBySpaceId = [];
        foreach ($foundNodes->getElements() as $foundNode) {
            $nodesBySpaceId[(int)$foundNode->driveSpaceId] ??= new DriveNodes();
            $nodesBySpaceId[(int)$foundNode->driveSpaceId]->add($foundNode);
        }
        $listItemsByNodeId = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            if (!isset($nodesBySpaceId[(int)$driveSpace->id])) {
                continue;
            }
            foreach ($driveNodesService->buildListItems($nodesBySpaceId[(int)$driveSpace->id], $driveSpace)->getElements() as $driveNodeListItem) {
                $listItemsByNodeId[(int)$driveNodeListItem->id] = $driveNodeListItem;
            }
        }
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($foundNodes->getElements() as $foundNode) {
            if (isset($listItemsByNodeId[(int)$foundNode->id])) {
                $driveNodeListItem = $listItemsByNodeId[(int)$foundNode->id];
                $driveNodeListItems->add($driveNodeListItem);
            }
        }
        return $driveNodeListItems;
    }

    /**
     * The offset of a continuation (empty = the first page).
     *
     * @throws BadRequestException
     */
    public static function parseContinuation(?string $continuation): int
    {
        if ($continuation === null || $continuation === '') {
            return 0;
        }
        if (!ctype_digit($continuation)) {
            throw new BadRequestException('continuation is the nextContinuation of the previous page.');
        }
        return (int)$continuation;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchPage;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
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
 * query over all those spaces ({@see DriveNodesService::findNodesOfSpacesByListQuery()}), offset pages. `inContent`
 * true searches the files' content where the tenant has the content index ({@see DriveContentSearchService}: names,
 * words and meaning fused, every hit accepted by PostgreSQL); without it, or when the index does not answer, the
 * search answers by name and names `inContent` an unsupported filter, never dropped silently and never an error.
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
        $includeSystemOfSpaceIds = $this->findSpaceIdsShowingSystemNodes($searchedSpaces, $includeSystem);
        if ($driveSearchRequest->inContent === true && trim($driveSearchRequest->query) !== '') {
            $driveContentSearchPage = $this->getDriveContentSearchService()->searchContentPage(
                trim($driveSearchRequest->query),
                $driveNodeListQuery,
                $searchedSpaceIds,
                $includeSystemOfSpaceIds,
                $offset,
                $limit,
                (bool)($driveSearchRequest->includeBelowCut ?? false)
            );
            if ($driveContentSearchPage !== null) {
                return $this->buildContentSearchResult($driveSearchResult, $driveContentSearchPage, $driveNodeListQuery, $searchedSpaces, $includeSystemOfSpaceIds, $offset, $limit);
            }
        }
        $foundNodes = $this->getDriveNodesService()->findNodesOfSpacesByListQuery(
            $searchedSpaceIds,
            $driveNodeListQuery,
            $includeSystemOfSpaceIds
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
     * The answer of a content search: its page's hits in fused order as list items with their passage, page and match
     * (when the installed client knows these fields), `inContent` among the applied filters, the meaning flag.
     *
     * @param int[] $includeSystemOfSpaceIds
     */
    protected function buildContentSearchResult(DriveSearchResult $driveSearchResult, DriveContentSearchPage $driveContentSearchPage, DriveNodeListQuery $driveNodeListQuery, DriveSpaces $searchedSpaces, array $includeSystemOfSpaceIds, int $offset, int $limit): DriveSearchResult
    {
        $driveSearchResult->supportedSearchFilters = array_values(array_unique([...$driveSearchResult->supportedSearchFilters, DriveSearchRequest::FILTER_IN_CONTENT]));
        $driveSearchResult->unsupportedFilters = array_values(array_diff($driveSearchResult->unsupportedFilters, [DriveSearchRequest::FILTER_IN_CONTENT]));
        static::setPropertyWhenKnown($driveSearchResult, 'isContentSearchAvailable', true);
        static::setPropertyWhenKnown($driveSearchResult, 'isMeaningSearchAvailable', $driveContentSearchPage->isMeaningSearchAvailable);
        static::setPropertyWhenKnown($driveSearchResult, 'isMeaningSkipped', $driveContentSearchPage->meaningSkipped);
        static::setPropertyWhenKnown($driveSearchResult, 'meaningSkippedReason', $driveContentSearchPage->meaningSkippedReason);
        static::setPropertyWhenKnown($driveSearchResult, 'isQualityCutApplied', $driveContentSearchPage->isQualityCutApplied);
        static::setPropertyWhenKnown($driveSearchResult, 'belowCutCount', $driveContentSearchPage->belowCutCount);
        if (property_exists($driveSearchResult, 'unreadableFileCount')) {
            $searchedSpaceIdsOfCount = [];
            foreach ($searchedSpaces->getElements() as $driveSpace) {
                $searchedSpaceIdsOfCount[] = (int)$driveSpace->id;
            }
            $driveSearchResult->unreadableFileCount = $this->getDriveContentSearchService()->countUnreadableFiles($searchedSpaceIdsOfCount, $driveNodeListQuery, $includeSystemOfSpaceIds);
        }
        $hitNodeIds = [];
        foreach ($driveContentSearchPage->hits->getElements() as $driveContentSearchHit) {
            $hitNodeIds[] = $driveContentSearchHit->driveNodeId;
        }
        $nodesById = [];
        if ($hitNodeIds !== []) {
            $pageListQuery = clone $driveNodeListQuery;
            $pageListQuery->nameQuery = null;
            $pageListQuery->driveNodeIds = $hitNodeIds;
            $pageListQuery->offset = 0;
            $pageListQuery->limit = count($hitNodeIds);
            $searchedSpaceIds = [];
            foreach ($searchedSpaces->getElements() as $driveSpace) {
                $searchedSpaceIds[] = (int)$driveSpace->id;
            }
            foreach ($this->getDriveNodesService()->findNodesOfSpacesByListQuery($searchedSpaceIds, $pageListQuery, $includeSystemOfSpaceIds)->getElements() as $driveNode) {
                $nodesById[(int)$driveNode->id] = $driveNode;
            }
        }
        $orderedNodes = new DriveNodes();
        foreach ($hitNodeIds as $hitNodeId) {
            if (isset($nodesById[$hitNodeId])) {
                $orderedNodes->add($nodesById[$hitNodeId]);
            }
        }
        $driveNodeListItems = $this->withoutHitsOutsideSearchedSpaces($this->buildListItemsOfSpaces($orderedNodes, $searchedSpaces), $searchedSpaces);
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            $driveContentSearchHit = $driveContentSearchPage->hits->findHitOfNode((int)$driveNodeListItem->id);
            if ($driveContentSearchHit === null) {
                continue;
            }
            $passage = $driveContentSearchHit->passage ?? static::buildDescriptionMatchLine($driveContentSearchHit, $driveNodeListItem);
            static::setPropertyWhenKnown($driveNodeListItem, 'passage', $passage);
            static::setPropertyWhenKnown($driveNodeListItem, 'page', $driveContentSearchHit->page);
            static::setPropertyWhenKnown($driveNodeListItem, 'pageKind', $driveContentSearchHit->pageKind);
            static::setPropertyWhenKnown($driveNodeListItem, 'line', $driveContentSearchHit->line);
            static::setPropertyWhenKnown($driveNodeListItem, 'matchedBy', $driveContentSearchHit->matchedBy);
            static::setPropertyWhenKnown($driveNodeListItem, 'matchedPart', $driveContentSearchHit->matchedPart);
            static::setPropertyWhenKnown($driveNodeListItem, 'rankClass', $driveContentSearchHit->rankClass);
            static::setPropertyWhenKnown($driveNodeListItem, 'searchScore', round($driveContentSearchHit->score, 6));
            static::setPropertyWhenKnown($driveNodeListItem, 'isBelowCut', $driveContentSearchHit->isBelowCut);
            if (property_exists($driveNodeListItem, 'nameHighlights') && class_exists(DriveTextRanges::class)) {
                $driveNodeListItem->nameHighlights = DriveTextRanges::findWordRanges((string)$driveNodeListItem->name, $driveContentSearchPage->queryTokens, true);
                $driveNodeListItem->passageHighlights = $passage !== null ? DriveTextRanges::findWordRanges($passage, $driveContentSearchPage->queryTokens) : null;
            }
            static::setPropertyWhenKnown($driveNodeListItem, 'isReadByOcr', $driveContentSearchHit->isReadByOcr);
            if ($driveContentSearchHit->meaningMatchText !== null) {
                static::setPropertyWhenKnown($driveNodeListItem, 'meaningMatchText', $driveContentSearchHit->meaningMatchText);
            }
        }
        $driveSearchResult->items = $driveNodeListItems;
        if ($driveContentSearchPage->hasMore) {
            $driveSearchResult->nextContinuation = (string)($offset + $limit);
        }
        return $driveSearchResult;
    }

    /**
     * Where a search looked, for its answer (when the installed client knows `scope`): the folder with its subfolders
     * (`inFolderId`), one space (a connected drive for an external space), or every searched space of ours
     *
     * @param int[] $searchedSpaceIds
     */
    public static function buildSearchScope(?DriveSpace $driveSpace, ?int $folderNodeId, array $searchedSpaceIds = []): ?object
    {
        if (!class_exists(DriveSearchScope::class)) {
            return null;
        }
        if ($driveSpace === null) {
            return DriveSearchScope::create(DriveSearchScope::KIND_ALL_SPACES, null, null, $searchedSpaceIds !== [] ? count($searchedSpaceIds) : null);
        }
        if ($folderNodeId !== null) {
            return DriveSearchScope::create(DriveSearchScope::KIND_FOLDER, (int)$driveSpace->id, $folderNodeId);
        }
        return DriveSearchScope::create($driveSpace->isExternal() ? DriveSearchScope::KIND_CONNECTED_DRIVE : DriveSearchScope::KIND_SPACE, (int)$driveSpace->id);
    }

    /**
     * The match line of a file found by its facts (`matchedPart` DESCRIPTION, e.g. a picture by its caption): its
     * description, else its tags (foreign text: shown as text, never interpreted); null for any other hit or a file
     * without either (its name is the match then).
     */
    public static function buildDescriptionMatchLine(DriveContentSearchHit $driveContentSearchHit, object $driveNodeListItem): ?string
    {
        if ($driveContentSearchHit->matchedPart !== DriveContentSearchHit::MATCHED_PART_DESCRIPTION) {
            return null;
        }
        $description = trim((string)($driveNodeListItem->description ?? ''));
        if ($description === '') {
            $description = trim(implode(', ', array_map('strval', is_array($driveNodeListItem->tags ?? null) ? $driveNodeListItem->tags : [])));
        }
        if ($description === '') {
            // a picture without description or tags: its machine caption
            $description = trim((string)$driveContentSearchHit->captionText);
        }
        return $description !== '' ? mb_substr($description, 0, DriveContentSearchService::PASSAGE_CHARACTERS) : null;
    }

    /**
     * Sets a field the installed client may not know yet (the content search's fields came with a later client
     * release): skipped on an older client, so the answer is the one it documents.
     */
    public static function setPropertyWhenKnown(object $target, string $propertyName, mixed $value): void
    {
        if (property_exists($target, $propertyName)) {
            $target->{$propertyName} = $value;
        }
    }

    /**
     * The filters of the request that a search of our spaces does not apply: `inContent` true when the tenant has no
     * content search ({@see searchReadableSpaces()} takes it out of the list when the content search answered).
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
            $driveNodeListQuery->belowFolderNodeId = $driveSearchRequest->belowFolderNodeId;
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

    protected function getDriveContentSearchService(): DriveContentSearchService
    {
        /** @var DriveContentSearchService $driveContentSearchService */
        $driveContentSearchService = DDDService::instance()->getService(DriveContentSearchService::class);
        return $driveContentSearchService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}

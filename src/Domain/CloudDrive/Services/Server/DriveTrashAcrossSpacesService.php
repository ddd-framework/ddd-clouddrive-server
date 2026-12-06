<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Trash\DriveTrashCoveredSpaces;
use DDD\Domain\CloudDrive\Entities\Server\Trash\DriveTrashEntriesPage;
use DDD\Domain\CloudDrive\Entities\Server\Trash\DriveTrashPagePosition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashArea;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashAreas;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListItem as ServerDriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Server\Trash\DriveTrashEntry;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\DriveTrashOverviewService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/**
 * The trash over every space the caller reads (C20): what was trashed on its own — files and folders
 * ({@see DriveNodesService::findTrashedNodes()}) and older versions of live files
 * ({@see DriveVersionsService::findTrashedVersions()}) — in one list, most recently trashed first, keyset pages (the
 * cursor names the last entry: trashed at, kind, id; stable while entries come and go); per space its count and the
 * caller's rights. The spaces are those the drive's space rights let the caller read (the audience included: a partner
 * reads only its spaces), never an external one, at most {@see MAX_SPACES} (more: the answer says `isCut`). Named
 * spaces (`spaceIds`) go into the rights query itself. The page is one query over both tables limited to those
 * spaces, so rights are the space rights, as on C5 and D8.
 */
class DriveTrashAcrossSpacesService extends Service
{
    /** @var int The most spaces one answer covers */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 100;

    public const int MAX_LIMIT = DriveTrashOverviewService::MAX_PAGE_LIMIT;

    public const string KIND_NODE = DriveTrashEntry::KIND_NODE;

    public const string KIND_VERSION = DriveTrashEntry::KIND_VERSION;

    /** @var string Prefix of a keyset cursor (`k:` + base64url of [trashedAt, kind, id] of the page's last entry) */
    public const string KEYSET_CURSOR_PREFIX = 'k:';

    public static function normalizeLimit(?int $limit): int
    {
        return max(1, min(static::MAX_LIMIT, $limit ?? static::DEFAULT_LIMIT));
    }

    /**
     * The spaces an answer covers: readable by the caller, not external, only those of `$onlySpaceIds` when it names
     * some (asked in the rights query itself: an id the caller does not read is left out), at most {@see MAX_SPACES};
     * `isCut` when the caller reads more than that (the answer covers the first ones by id)
     *
     * @param int[] $onlySpaceIds
     */
    public function findCoveredSpaces(array $onlySpaceIds): DriveTrashCoveredSpaces
    {
        $isCut = false;
        $coveredSpaces = new DriveSpaces();
        $driveSpacesService = $this->getDriveSpacesService();
        if ($onlySpaceIds !== []) {
            $readableSpaceIds = $driveSpacesService->findSpaceIdsWithRight($onlySpaceIds, DBDriveSpace::RIGHT_READ);
            sort($readableSpaceIds);
            if (count($readableSpaceIds) > static::MAX_SPACES) {
                $isCut = true;
                $readableSpaceIds = array_slice($readableSpaceIds, 0, static::MAX_SPACES);
            }
            $readableSpaces = $this->findSpacesByIds($readableSpaceIds);
        } else {
            $readableSpaces = $driveSpacesService->findAll(null, static::MAX_SPACES + 1, false);
        }
        if (!$readableSpaces instanceof DriveSpaces) {
            return DriveTrashCoveredSpaces::create($coveredSpaces, $isCut);
        }
        foreach ($readableSpaces->getElements() as $driveSpace) {
            if (!$driveSpace instanceof DriveSpace || $driveSpace->isExternal()) {
                continue;
            }
            if ($coveredSpaces->count() >= static::MAX_SPACES) {
                $isCut = true;
                break;
            }
            $coveredSpaces->add($driveSpace);
        }
        return DriveTrashCoveredSpaces::create($coveredSpaces, $isCut);
    }

    /** The keyset cursor after a page's last entry: its trashed at (as stored), kind and id */
    public static function buildKeysetCursor(DriveTrashPagePosition $lastEntryPosition): string
    {
        $payload = json_encode([$lastEntryPosition->trashedAt, $lastEntryPosition->kind, $lastEntryPosition->id], JSON_THROW_ON_ERROR);
        return static::KEYSET_CURSOR_PREFIX . rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * The position a keyset cursor names, null for no cursor
     *
     * @throws DriveServiceBadRequestException a cursor that is no keyset cursor of this route
     */
    public static function parseKeysetCursor(?string $cursor): ?DriveTrashPagePosition
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (!str_starts_with($cursor, static::KEYSET_CURSOR_PREFIX)) {
            throw static::buildInvalidCursorException();
        }
        $decoded = base64_decode(strtr(substr($cursor, strlen(static::KEYSET_CURSOR_PREFIX)), '-_', '+/'), true);
        $payload = $decoded !== false ? json_decode($decoded, true) : null;
        if (!is_array($payload) || count($payload) !== 3 || !is_string($payload[0]) || !in_array($payload[1], [static::KIND_NODE, static::KIND_VERSION], true) || !is_int($payload[2])
            || strtotime($payload[0]) === false) {
            throw static::buildInvalidCursorException();
        }
        return DriveTrashPagePosition::create($payload[0], $payload[1], $payload[2]);
    }

    /** The 400 `INVALID_CURSOR` of a cursor that is no keyset cursor of this route */
    protected static function buildInvalidCursorException(): DriveServiceBadRequestException
    {
        return DriveServiceBadRequestException::withReason(DriveReasonCodes::INVALID_CURSOR, 'The cursor is not valid for this list.');
    }

    /** Per covered space: its name, how many entries its trash holds, the caller's rights there, its trash retention */
    public function buildAreas(DriveSpaces $coveredSpaces): DriveTrashAreas
    {
        $driveSpacesService = $this->getDriveSpacesService();
        $driveSpaceIds = static::spaceIdsOf($coveredSpaces);
        $writableSpaceIds = array_flip($driveSpacesService->findSpaceIdsWithRight($driveSpaceIds, DBDriveSpace::RIGHT_WRITE));
        // emptying and purging: MANAGE, or WRITE with a grant's `canEmptyTrash` (the entries' `canPurge` follows it)
        $trashEmptyingSpaceIds = array_flip($driveSpacesService->findSpaceIdsWithRight($driveSpaceIds, DBDriveSpace::RIGHT_EMPTY_TRASH));
        $entryCounts = $this->countEntriesBySpace($driveSpaceIds);
        $driveTrashAreas = new DriveTrashAreas();
        foreach ($coveredSpaces->getElements() as $driveSpace) {
            $driveSpaceId = (int)$driveSpace->id;
            $driveTrashArea = new DriveTrashArea();
            $driveTrashArea->driveSpaceId = $driveSpaceId;
            $driveTrashArea->displayName = $driveSpacesService->buildSpaceDisplayName($driveSpace);
            $driveTrashArea->entryCount = $entryCounts[$driveSpaceId] ?? 0;
            $driveTrashArea->canRestore = isset($writableSpaceIds[$driveSpaceId]);
            $driveTrashArea->canEmpty = isset($trashEmptyingSpaceIds[$driveSpaceId]);
            $driveTrashArea->trashRetentionDays = $driveSpace->getTrashRetentionDays();
            $driveTrashAreas->add($driveTrashArea);
        }
        return $driveTrashAreas;
    }

    /**
     * One page of the entries of `$entrySpaceIds` (a subset of the covered spaces), most recently trashed first, after
     * `$after` (the keyset of the previous page's last entry; null = the first page). One more row is read: the page's
     * `nextCursor` only when a next entry exists (never an empty last page). The keyset (trashedAt DESC, kind, id DESC) is unique
     * (a node and a version may share an id, never a kind and an id), so a page neither repeats nor skips an entry
     * when others are trashed or restored meanwhile.
     *
     * @param int[] $entrySpaceIds
     */
    public function findEntries(DriveTrashAreas $driveTrashAreas, DriveSpaces $coveredSpaces, array $entrySpaceIds, ?DriveTrashPagePosition $after, int $limit): DriveTrashEntriesPage
    {
        $nextCursor = null;
        $driveTrashEntries = new DriveTrashEntries();
        if ($entrySpaceIds === []) {
            return DriveTrashEntriesPage::create($driveTrashEntries, $nextCursor);
        }
        $parameters = ['spaceIds' => $entrySpaceIds, 'pageLimit' => $limit + 1];
        $types = ['spaceIds' => ArrayParameterType::INTEGER, 'pageLimit' => ParameterType::INTEGER];
        $keysetCondition = '';
        if ($after !== null) {
            $keysetCondition = 'WHERE ("entry"."trashedAt" < CAST(:afterTrashedAt AS TIMESTAMP)
                 OR ("entry"."trashedAt" = CAST(:afterTrashedAt AS TIMESTAMP) AND ("entry"."kind" > :afterKind
                     OR ("entry"."kind" = :afterKind AND "entry"."id" < :afterId))))';
            $parameters += ['afterTrashedAt' => $after->trashedAt, 'afterKind' => $after->kind, 'afterId' => $after->id];
            $types += ['afterId' => ParameterType::INTEGER];
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $pageRows = $connection->fetchAllAssociative(
            'SELECT "entry"."kind", "entry"."id", "entry"."driveSpaceId", "entry"."trashedAt" FROM (' . static::buildEntriesUnionSql() . ') "entry"
             ' . $keysetCondition . '
             ORDER BY "entry"."trashedAt" DESC, "entry"."kind" ASC, "entry"."id" DESC
             LIMIT :pageLimit',
            $parameters,
            $types
        );
        if (count($pageRows) > $limit) {
            $pageRows = array_slice($pageRows, 0, $limit);
            $lastPageRow = $pageRows[$limit - 1];
            $nextCursor = static::buildKeysetCursor(DriveTrashPagePosition::create((string)$lastPageRow['trashedAt'], (string)$lastPageRow['kind'], (int)$lastPageRow['id']));
        }
        $nodeIdsBySpace = [];
        $versionIdsBySpace = [];
        foreach ($pageRows as $pageRow) {
            if ($pageRow['kind'] === static::KIND_VERSION) {
                $versionIdsBySpace[(int)$pageRow['driveSpaceId']][] = (int)$pageRow['id'];
            } else {
                $nodeIdsBySpace[(int)$pageRow['driveSpaceId']][] = (int)$pageRow['id'];
            }
        }
        $assembledEntries = [];
        foreach ($coveredSpaces->getElements() as $driveSpace) {
            $driveSpaceId = (int)$driveSpace->id;
            $nodeIds = $nodeIdsBySpace[$driveSpaceId] ?? [];
            $versionIds = $versionIdsBySpace[$driveSpaceId] ?? [];
            if ($nodeIds === [] && $versionIds === []) {
                continue;
            }
            foreach ($this->assembleEntriesOfSpace($driveTrashAreas, $driveSpace, $nodeIds, $versionIds)->getElements() as $driveTrashEntry) {
                $assembledEntries[$driveTrashEntry->kind . '-' . $driveTrashEntry->id] = $driveTrashEntry;
            }
        }
        // the page's order (trashedAt to the microsecond), not a re-sort
        foreach ($pageRows as $pageRow) {
            $entryKey = $pageRow['kind'] . '-' . (int)$pageRow['id'];
            if (isset($assembledEntries[$entryKey])) {
                $driveTrashEntries->add($assembledEntries[$entryKey]);
            }
        }
        return DriveTrashEntriesPage::create($driveTrashEntries, $nextCursor);
    }

    /**
     * The entries of one space's nodes and versions of the page, built with the trash list's own assembly (original
     * folder path or "folder gone", the version's file and path)
     *
     * @param int[] $nodeIds
     * @param int[] $versionIds
     */
    protected function assembleEntriesOfSpace(DriveTrashAreas $driveTrashAreas, DriveSpace $driveSpace, array $nodeIds, array $versionIds): DriveTrashEntries
    {
        /** @var DriveTrashOverviewService $driveTrashOverviewService */
        $driveTrashOverviewService = DDDService::instance()->getService(DriveTrashOverviewService::class);
        $areaOfSpace = $driveTrashAreas->getByUniqueKey(DriveTrashArea::uniqueKeyStatic((string)(int)$driveSpace->id));
        // a working copy: the assembly counts what it adds, the area keeps the count of the whole trash
        $assemblyArea = clone $areaOfSpace;
        $assembledEntries = new DriveTrashEntries();
        $trashedItems = new DriveNodeListItems();
        if ($nodeIds !== []) {
            $trashedNodes = $this->findNodesByIds($nodeIds);
            $trashedItems = $this->getDriveNodesService()->buildListItems($trashedNodes, $driveSpace);
            $driveTrashOverviewService->addNodeEntries($assembledEntries, $assemblyArea, $trashedItems, $this->buildOriginFolderPaths($trashedNodes));
        }
        if ($versionIds !== []) {
            $driveTrashOverviewService->addVersionEntries($assembledEntries, $assemblyArea, $this->getDriveVersionsService()->buildTrashedVersionItems($driveSpace, $this->findVersionsByIds($versionIds)));
        }
        return static::withFileOrigins($assembledEntries, $trashedItems);
    }

    /**
     * The entries as the server's {@see DriveTrashEntry} with the origins of each trashed file (its node's, its shown
     * version's) from its list item; folders and versions trashed on their own keep them null
     */
    public static function withFileOrigins(DriveTrashEntries $assembledEntries, DriveNodeListItems $trashedItems): DriveTrashEntries
    {
        $trashedItemsById = [];
        foreach ($trashedItems->getElements() as $trashedItem) {
            $trashedItemsById[$trashedItem->id] = $trashedItem;
        }
        $spaceEntries = new DriveTrashEntries();
        foreach ($assembledEntries->getElements() as $assembledEntry) {
            $driveTrashEntry = DriveTrashEntry::fromClientEntry($assembledEntry);
            $trashedItem = $driveTrashEntry->kind === static::KIND_NODE ? ($trashedItemsById[$driveTrashEntry->id] ?? null) : null;
            if ($trashedItem instanceof ServerDriveNodeListItem) {
                $driveTrashEntry->origin = $trashedItem->origin;
                $driveTrashEntry->currentVersionOrigin = $trashedItem->currentVersionOrigin;
            }
            $spaceEntries->add($driveTrashEntry);
        }
        return $spaceEntries;
    }

    /**
     * The path of every live folder a trashed node of the page lay in (`` for the root); a folder that is gone or in
     * the trash itself is left out (the entry then says so: a restore goes to the root)
     *
     * @return array<int, string>
     */
    protected function buildOriginFolderPaths(DriveNodes $trashedNodes): array
    {
        $driveNodesService = $this->getDriveNodesService();
        $folderPaths = [];
        foreach ($trashedNodes->getElements() as $trashedNode) {
            $parentNodeId = $trashedNode->parentNodeId;
            if ($parentNodeId === null || array_key_exists($parentNodeId, $folderPaths)) {
                continue;
            }
            $parentNode = $driveNodesService->find((int)$parentNodeId, false);
            if ($parentNode instanceof DriveNode && $parentNode->isFolder() && $parentNode->trashedAt === null) {
                $folderPaths[(int)$parentNodeId] = $driveNodesService->buildPath($parentNode);
            }
        }
        return $folderPaths;
    }

    /**
     * How many entries each space's trash holds (nodes trashed on their own, versions of live files)
     *
     * @param int[] $driveSpaceIds
     * @return array<int, int>
     */
    protected function countEntriesBySpace(array $driveSpaceIds): array
    {
        if ($driveSpaceIds === []) {
            return [];
        }
        $countRows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "entry"."driveSpaceId", COUNT(*) AS "entryCount" FROM (' . static::buildEntriesUnionSql() . ') "entry" GROUP BY "entry"."driveSpaceId"',
            ['spaceIds' => $driveSpaceIds],
            ['spaceIds' => ArrayParameterType::INTEGER]
        );
        $entryCounts = [];
        foreach ($countRows as $countRow) {
            $entryCounts[(int)$countRow['driveSpaceId']] = (int)$countRow['entryCount'];
        }
        return $entryCounts;
    }

    /** The trash of the spaces of `:spaceIds` as rows (kind, id, driveSpaceId, trashedAt): the same sets as C5 and D8 */
    protected static function buildEntriesUnionSql(): string
    {
        $nodeTableName = DBDriveNodeModel::getTableName();
        $versionTableName = DBDriveFileVersionModel::getTableName();
        return 'SELECT \'' . static::KIND_NODE . '\' AS "kind", "node"."id", "node"."driveSpaceId", "node"."trashedAt"
                FROM "' . $nodeTableName . '" "node"
                WHERE "node"."driveSpaceId" IN (:spaceIds) AND "node"."trashedAt" IS NOT NULL AND "node"."trashedWithNodeId" IS NULL
                UNION ALL
                SELECT \'' . static::KIND_VERSION . '\' AS "kind", "version"."id", "version"."driveSpaceId", "version"."trashedAt"
                FROM "' . $versionTableName . '" "version"
                JOIN "' . $nodeTableName . '" "liveNode" ON "liveNode"."id" = "version"."driveNodeId" AND "liveNode"."trashedAt" IS NULL
                WHERE "version"."driveSpaceId" IN (:spaceIds) AND "version"."trashedAt" IS NOT NULL';
    }

    /** @param int[] $driveSpaceIds */
    protected function findSpacesByIds(array $driveSpaceIds): DriveSpaces
    {
        if ($driveSpaceIds === []) {
            return new DriveSpaces();
        }
        $driveSpacesService = $this->getDriveSpacesService();
        $repoClass = $driveSpacesService->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.id IN (:driveSpaceIds)")->setParameter('driveSpaceIds', $driveSpaceIds)->orderBy("{$alias}.id", 'ASC');
        $driveSpaces = $repoClass->find($queryBuilder, false);
        return $driveSpaces instanceof DriveSpaces ? $driveSpaces : new DriveSpaces();
    }

    /** @param int[] $nodeIds */
    protected function findNodesByIds(array $nodeIds): DriveNodes
    {
        $driveNodes = new DriveNodes();
        foreach ($nodeIds as $nodeId) {
            $driveNode = $this->getDriveNodesService()->find($nodeId, false);
            if ($driveNode instanceof DriveNode) {
                $driveNodes->add($driveNode);
            }
        }
        return $driveNodes;
    }

    /** @param int[] $versionIds */
    protected function findVersionsByIds(array $versionIds): DriveFileVersions
    {
        $driveFileVersions = new DriveFileVersions();
        foreach ($versionIds as $versionId) {
            $driveFileVersion = $this->getDriveVersionsService()->find($versionId, false);
            if ($driveFileVersion !== null) {
                $driveFileVersions->add($driveFileVersion);
            }
        }
        return $driveFileVersions;
    }

    /** @return int[] */
    protected static function spaceIdsOf(DriveSpaces $driveSpaces): array
    {
        $driveSpaceIds = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $driveSpaceIds[] = (int)$driveSpace->id;
        }
        return $driveSpaceIds;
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

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}

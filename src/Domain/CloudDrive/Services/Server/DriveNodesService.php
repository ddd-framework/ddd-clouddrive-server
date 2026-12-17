<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivatives;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSystemFolderSettingsList;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFamilyCount;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeBulkSkipWithCode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFamilyCounts;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveLocationReference;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveLocationResolution;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeCounts;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacets;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacetValue;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacetValues;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchDayWindows;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodes;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Query\DriveDqlFunctions;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveUploader;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveUploaders;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use Throwable;

/**
 * Folders, files and links of a space: lookup by path, listing, creating folders, renaming, moving, tags and
 * descriptions, trash and restore. Paths are `/`-separated names below the space's root, e.g. `reports/Plan.md`.
 * Every read runs under the space rights of the caller; writes check the write right of the space first.
 *
 * @method DriveNode|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveNodes findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 * @method DBDriveNode getEntityRepoClassInstance()
 * @method DBDriveNodes getEntitySetRepoClassInstance()
 */
class DriveNodesService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveNode::class;

    public const int MAX_PATH_DEPTH = 64;
    public const int MAX_LIST_LIMIT = 1000;

    /** @var int Folders one folder-tree call answers at most */
    public const int MAX_FOLDER_TREE_SIZE = 5000;

    /** @var string The cursor of a filtered or reordered list: the offset of the next page */
    public const string OFFSET_CURSOR_PREFIX = 'o:';

    public const string BULK_ACTION_MOVE = 'MOVE';
    public const string BULK_ACTION_TRASH = 'TRASH';
    public const string BULK_ACTION_RESTORE = 'RESTORE';

    /** @var string[] Families a list filter accepts: every family, OTHER = the files no other family takes */
    public const array FILTERABLE_FAMILIES = DriveFileFamily::FAMILIES;

    /** @var int The creators one C18 answer holds at most (more: `isTruncated`) */
    public const int MAX_UPLOADERS = 500;

    /**
     * @var array<string, string[]> A search kind ({@see DriveSearchRequest::KINDS}) → the file families it stands for;
     * TEXT is every file read as text (TEXT and CODE). Pending client change: the client's
     * `DriveSearchRequest::FAMILIES_BY_KIND` holds lists from its next release on (0.10.2: one family, TEXT without CODE).
     */
    public const array FAMILIES_BY_KIND = [
        DriveSearchRequest::KIND_PDF => [DriveFileFamily::FAMILY_PDF],
        DriveSearchRequest::KIND_DOCUMENT => [DriveFileFamily::FAMILY_DOCUMENT],
        DriveSearchRequest::KIND_SPREADSHEET => [DriveFileFamily::FAMILY_SPREADSHEET],
        DriveSearchRequest::KIND_PRESENTATION => [DriveFileFamily::FAMILY_PRESENTATION],
        DriveSearchRequest::KIND_IMAGE => [DriveFileFamily::FAMILY_IMAGE],
        DriveSearchRequest::KIND_TEXT => [DriveFileFamily::FAMILY_TEXT, DriveFileFamily::FAMILY_CODE],
    ];

    /** @var array<string, int> The rank of a blob state for `orderBy=status` (clean first, what blocks reading last) */
    public const array STATUS_ORDER_RANKS = [
        DriveBlob::STATE_RELEASED => 0,
        DriveBlob::STATE_UPLOADING => 1,
        DriveBlob::STATE_STAGED => 2,
        DriveBlob::STATE_PENDING => 2,
        DriveBlob::STATE_SCAN_FAILED => 3,
        DriveBlob::STATE_FAILED => 3,
        DriveBlob::STATE_BLOCKED => 5,
        DriveBlob::STATE_PURGING => 6,
    ];

    /** @var int The rank of a BLOCKED blob refused by policy or the scanner's size limit (scan status BLOCKED, not INFECTED) */
    public const int STATUS_ORDER_RANK_BLOCKED_BY_POLICY = 4;

    /** @var string The cursor of a listing: the last name of the previous page */
    public const string LIST_CURSOR_PREFIX = 'n:';

    /**
     * A node a PREPARED transfer holds (docs/api.md 4.3: move, trash, metadata, a new version) answers 409
     * `NODE_LOCKED_BY_TRANSFER` until the transfer is finalized.
     *
     * @throws DriveServiceConflictException
     */
    public static function requireNodeNotLockedByTransfer(DriveNode $driveNode): void
    {
        $lockingTransferId = $driveNode->lockedByDriveTransferId ?? null;
        if ($lockingTransferId !== null) {
            throw DriveServiceConflictException::withReason(
                DriveReasonCodes::NODE_LOCKED_BY_TRANSFER,
                sprintf('"%s" is held by transfer %d until it is finalized.', (string)$driveNode->name, (int)$lockingTransferId)
            );
        }
    }

    /**
     * A folder a write puts something into (a new file or version, a new folder, a moved node): its row is held FOR SHARE
     * and read again, so a concurrent trash or transfer lock waits for this write or is seen by it. In the trash: 409
     * `FOLDER_TRASHED`; held by a PREPARED transfer: 409 `NODE_LOCKED_BY_TRANSFER`.
     *
     * @throws DriveServiceConflictException
     */
    public static function requireWritableFolder(DriveNode $folderNode): void
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT ("trashedAt" IS NOT NULL) AS "isTrashed", "lockedByDriveTransferId" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "id" = ? FOR SHARE',
            [(int)$folderNode->id]
        );
        if ($row !== false && $row['isTrashed']) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::FOLDER_TRASHED, sprintf('"%s" is in the trash: restore it first.', (string)$folderNode->name));
        }
        if ($row !== false && $row['lockedByDriveTransferId'] !== null) {
            throw DriveServiceConflictException::withReason(
                DriveReasonCodes::NODE_LOCKED_BY_TRANSFER,
                sprintf('"%s" is held by transfer %d until it is finalized.', (string)$folderNode->name, (int)$row['lockedByDriveTransferId'])
            );
        }
    }

    /** The root folder of the space */
    public function findRootNode(DriveSpace $driveSpace): ?DriveNode
    {
        if ($driveSpace->rootNodeId !== null) {
            $rootNode = $this->findNodeOfSpace($driveSpace, (int)$driveSpace->rootNodeId);
            if ($rootNode !== null) {
                return $rootNode;
            }
        }
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")->andWhere("{$alias}.parentNodeId IS NULL")
            ->setParameter('driveSpaceId', (int)$driveSpace->id);
        $rootNode = $repoClass->find($queryBuilder, false);
        return $rootNode instanceof DriveNode ? $rootNode : null;
    }

    /** A node of the space by id (trashed ones too), under the caller's rights */
    public function findNodeOfSpace(DriveSpace $driveSpace, int $driveNodeId): ?DriveNode
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.id = :driveNodeId")->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->setParameter('driveNodeId', $driveNodeId)->setParameter('driveSpaceId', (int)$driveSpace->id);
        $driveNode = $repoClass->find($queryBuilder, false);
        return $driveNode instanceof DriveNode ? $driveNode : null;
    }

    /** The live child of a folder with exactly this name (case-sensitive) */
    public function findChildByName(DriveNode $folderNode, string $name): ?DriveNode
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.parentNodeId = :parentNodeId")
            ->andWhere("{$alias}.nameSlot = :nameSlot")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->setParameter('driveSpaceId', (int)$folderNode->driveSpaceId)
            ->setParameter('parentNodeId', (int)$folderNode->id)
            ->setParameter('nameSlot', $name);
        $driveNode = $repoClass->find($queryBuilder, false);
        // the comparison of the database may fold case or accents: the name decides
        return $driveNode instanceof DriveNode && $driveNode->name === $name ? $driveNode : null;
    }

    /**
     * The live node at a path below the root ('' = the root); null when a segment is missing.
     *
     * @throws BadRequestException
     */
    public function findNodeByPath(DriveSpace $driveSpace, string $path): ?DriveNode
    {
        $currentNode = $this->findRootNode($driveSpace);
        foreach (static::splitPath($path) as $pathSegment) {
            if ($currentNode === null || !$currentNode->isFolder()) {
                return null;
            }
            $currentNode = $this->findChildByName($currentNode, $pathSegment);
        }
        return $currentNode;
    }

    /**
     * The folder at the path, created with every missing parent.
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findOrCreateFolderPath(DriveSpace $driveSpace, string $path, ?string $actorPrincipalKey = null, ?string $workingCopyKey = null): DriveNode
    {
        $currentNode = $this->findRootNode($driveSpace);
        if ($currentNode === null) {
            throw new NotFoundException(sprintf('Drive space %d has no root folder.', (int)$driveSpace->id));
        }
        foreach (static::splitPath($path) as $pathSegment) {
            $childNode = $this->findChildByName($currentNode, $pathSegment);
            if ($childNode === null) {
                // the folder's lock, then a second look: a write at the same moment may have created it meanwhile
                $this->lockFolderForNameClaim($currentNode);
                $childNode = $this->findChildByName($currentNode, $pathSegment)
                    ?? $this->createFolder($driveSpace, $currentNode, $pathSegment, $actorPrincipalKey, $workingCopyKey);
            }
            if (!$childNode->isFolder()) {
                throw new BadRequestException(sprintf('"%s" is a file, not a folder.', $this->buildPath($childNode)));
            }
            $currentNode = $childNode;
        }
        return $currentNode;
    }

    /**
     * The one character rule of every new or changed node name (docs/api.md 4.14): 400 `NAME_UNSAFE_CHARACTERS` for a
     * control, text-direction or invisible character ({@see ServerDriveNode::UNSAFE_NAME_CHARACTERS_PATTERN}). Stored
     * names are never checked by it: they list, download, move, restore and transfer as they are.
     *
     * @throws DriveServiceBadRequestException NAME_UNSAFE_CHARACTERS
     */
    public static function requireNameWithoutUnsafeCharacters(string $name): void
    {
        $unsafeNameCharactersReason = ServerDriveNode::findUnsafeNameCharactersReason($name);
        if ($unsafeNameCharactersReason !== null) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::NAME_UNSAFE_CHARACTERS, $unsafeNameCharactersReason . '.');
        }
    }

    /**
     * A new folder in a folder. `$isNameCarriedOver`: the name is a stored node's (a transfer between spaces), so the
     * character rule of new names ({@see requireNameWithoutUnsafeCharacters()}) does not apply to it.
     *
     * @throws BadRequestException
     * @throws DriveServiceBadRequestException NAME_UNSAFE_CHARACTERS
     */
    public function createFolder(DriveSpace $driveSpace, DriveNode $parentNode, string $name, ?string $actorPrincipalKey = null, ?string $workingCopyKey = null, bool $isNameCarriedOver = false): DriveNode
    {
        if (!$isNameCarriedOver) {
            static::requireNameWithoutUnsafeCharacters($name);
        }
        $invalidNameReason = DriveNode::findInvalidNameReason($name);
        if ($invalidNameReason !== null) {
            throw new BadRequestException(sprintf('"%s": %s.', $name, $invalidNameReason));
        }
        // the folder's lock before its check: the check's FOR SHARE lock taken first would have to be upgraded for the
        // child count, and two writes upgrading at once deadlock
        $this->lockFolderForNameClaim($parentNode);
        static::requireWritableFolder($parentNode);
        if ($this->findChildByName($parentNode, $name) !== null) {
            throw new BadRequestException(sprintf('"%s" exists already in "%s".', $name, $this->buildPath($parentNode)));
        }
        $folderNode = DriveNode::newInstance();
        $folderNode->driveSpaceId = (int)$driveSpace->id;
        $folderNode->parentNodeId = (int)$parentNode->id;
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $folderNode->name = $name;
        $folderNode->nameSlot = $name;
        $folderNode->nameFolded = DriveNode::foldName($name);
        $folderNode->createdByPrincipalKey = $actorPrincipalKey ?? $this->findActingPrincipalKey();
        $folderNode->isSystem = $parentNode->isRoot() && $this->isSystemFolderName($name) ? true : (bool)$parentNode->isSystem;
        /** @var DriveNode $folderNode */
        $folderNode = $folderNode->update();
        $this->adjustChildCount((int)$parentNode->id, 1);
        $this->getDriveSpacesService()->adjustCounters((int)$driveSpace->id, 0, 1);
        $this->getDriveChangesService()->recordChange($folderNode, DriveChangeEvent::EVENT_CREATED, path: $this->buildPath($folderNode), workingCopyKey: $workingCopyKey);
        return $folderNode;
    }

    /**
     * One page of a folder's live children: folders first, then files, by name in natural order (case and accents do
     * not matter, "Datei 2" before "Datei 10"), the id last; `$cursor` ({@see buildListCursor()}) continues after the
     * last node of the previous page. System folders are left out unless `$includeSystem`.
     */
    public function findChildren(DriveNode $folderNode, ?string $cursor = null, int $limit = 100, bool $includeSystem = true): DriveNodes
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        DriveDqlFunctions::register($queryBuilder->getEntityManager()->getConfiguration());
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.parentNodeId = :parentNodeId")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->setParameter('driveSpaceId', (int)$folderNode->driveSpaceId)
            ->setParameter('parentNodeId', (int)$folderNode->id)
            ->setMaxResults(max(1, min(self::MAX_LIST_LIMIT, $limit)));
        $this->applyFoldersFirstOrder($queryBuilder, $alias);
        $queryBuilder->addSelect("DRIVE_NATURAL({$alias}.name) AS HIDDEN naturalName")
            ->addOrderBy('naturalName', 'ASC')
            ->addOrderBy("{$alias}.id", 'ASC');
        if (!$includeSystem) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        }
        $cursorParts = $cursor !== null && str_starts_with($cursor, self::LIST_CURSOR_PREFIX)
            ? explode("\t", substr($cursor, strlen(self::LIST_CURSOR_PREFIX)), 3) : null;
        if ($cursorParts !== null && count($cursorParts) >= 2) {
            $folderRankExpression = $this->buildFolderRankExpression($alias);
            // a cursor of 0.1 names no id: the names of one folder differ in the natural order too (it is deterministic)
            $cursorId = isset($cursorParts[2]) && ctype_digit($cursorParts[2]) ? (int)$cursorParts[2] : 0;
            $queryBuilder->andWhere(
                "({$folderRankExpression} > :cursorRank OR ({$folderRankExpression} = :cursorRank AND ("
                . "DRIVE_NATURAL({$alias}.name) > DRIVE_NATURAL(:cursorName)"
                . " OR (DRIVE_NATURAL({$alias}.name) = DRIVE_NATURAL(:cursorName) AND {$alias}.id > :cursorId))))"
            )
                ->setParameter('folderNodeType', DriveNode::NODE_TYPE_FOLDER)
                ->setParameter('cursorRank', $cursorParts[0] === DriveNode::NODE_TYPE_FOLDER ? 0 : 1)
                ->setParameter('cursorName', $cursorParts[1])
                ->setParameter('cursorId', $cursorId);
        }
        $driveNodes = $repoClass->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /** The cursor that continues a listing after this node: its kind, name and id (`n:<type>\t<name>\t<id>`) */
    public static function buildListCursor(DriveNode $driveNode): string
    {
        return self::LIST_CURSOR_PREFIX . $driveNode->nodeType . "\t" . $driveNode->name . "\t" . (int)$driveNode->id;
    }

    /**
     * The path of a node below its space's root, e.g. `reports/Plan.md` ('' for the root).
     */
    public function buildPath(DriveNode $driveNode): string
    {
        $pathSegments = [];
        $currentNode = $driveNode;
        $depth = 0;
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            while ($currentNode !== null && !$currentNode->isRoot() && $depth < self::MAX_PATH_DEPTH) {
                array_unshift($pathSegments, (string)$currentNode->name);
                $parentNode = $this->find((int)$currentNode->parentNodeId);
                $currentNode = $parentNode instanceof DriveNode ? $parentNode : null;
                $depth++;
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return implode('/', $pathSegments);
    }

    /**
     * The folders above a node, the root first and the node's own folder last (the root included).
     */
    public function findAncestors(DriveNode $driveNode): DriveNodes
    {
        $ancestorNodes = [];
        $currentNode = $driveNode;
        $depth = 0;
        while (!$currentNode->isRoot() && $depth < self::MAX_PATH_DEPTH) {
            $parentNode = $this->find((int)$currentNode->parentNodeId, false);
            if (!$parentNode instanceof DriveNode) {
                break;
            }
            array_unshift($ancestorNodes, $parentNode);
            $currentNode = $parentNode;
            $depth++;
        }
        $driveNodes = new DriveNodes();
        foreach ($ancestorNodes as $ancestorNode) {
            $driveNodes->add($ancestorNode);
        }
        return $driveNodes;
    }

    /**
     * Renames and/or moves a node inside its space. A folder is never moved into itself or one of its descendants.
     * Its writes run in one transaction (a savepoint inside the request's): the node, the system mark of its subtree
     * (set on a move into a system folder, cleared on a move out), the expiry clock of a subtree that enters a system
     * folder ({@see restartSystemFolderExpiryOfSubtree()}), the blobs a move puts back into the scan, the child counts
     * and the change event. The ingest messages of those blobs are sent after the commit (the request's, or this one's
     * when none is open); a failed send is logged and never fails the saved move: the blob stays PENDING and the maintenance's lost-ingest pass sends it again
     * ({@see DriveMaintenanceService::reingestStaleVersions()}).
     *
     * @throws BadRequestException
     */
    public function moveNode(DriveNode $driveNode, ?DriveNode $targetFolderNode, ?string $newName, ?string $workingCopyKey = null): DriveNode
    {
        static::requireNodeNotLockedByTransfer($driveNode);
        $this->requireWriteRight($driveNode);
        if ($driveNode->isRoot()) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_ROOT_FOLDER, 'The root folder cannot be moved or renamed.');
        }
        $previousPath = $this->buildPath($driveNode);
        $targetFolderNode ??= $this->find((int)$driveNode->parentNodeId, false);
        if (!$targetFolderNode instanceof DriveNode || !$targetFolderNode->isFolder() || $targetFolderNode->driveSpaceId !== $driveNode->driveSpaceId) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_INVALID, 'The target is no folder of the same space.');
        }
        if ($driveNode->isFolder() && $this->isNodeOrAncestor($driveNode, $targetFolderNode)) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_INTO_ITSELF, 'A folder cannot be moved into itself.');
        }
        // the folder it leaves and the one it enters, in the order of their ids, before the target's check (never a FOR
        // SHARE lock upgraded later) and before the name is checked and claimed
        $this->lockFoldersForNameClaim([(int)$driveNode->parentNodeId, (int)$targetFolderNode->id]);
        static::requireWritableFolder($targetFolderNode);
        $newName ??= (string)$driveNode->name;
        if ($newName !== $driveNode->name) {
            // only a changed name meets the character rule: a stored name that breaks it still moves
            static::requireNameWithoutUnsafeCharacters($newName);
        }
        $invalidNameReason = DriveNode::findInvalidNameReason($newName);
        if ($invalidNameReason !== null) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_INVALID, sprintf('"%s": %s.', $newName, $invalidNameReason));
        }
        $existingNode = $this->findChildByName($targetFolderNode, $newName);
        if ($existingNode !== null && $existingNode->id !== $driveNode->id) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_NAME_TAKEN, sprintf('"%s" exists already in "%s".', $newName, $this->buildPath($targetFolderNode)));
        }
        $isOutermostTransaction = !EntityManagerFactory::getInstance()->getConnection()->isTransactionActive();
        $this->getDriveTransactionsService()->runInTransaction($this->writeMovedNode(...), $driveNode, $targetFolderNode, $newName, $previousPath, $workingCopyKey);
        if ($isOutermostTransaction) {
            // committed here (no request transaction around it): the ingest of what the move put back into the scan is
            // sent now; inside a request it is sent after the request's commit
            $this->getDriveBlobsService()->getDriveAfterCommitService()->runPending();
        }
        return $driveNode;
    }

    /** {@see moveNode()} inside its transaction, after every check */
    protected function writeMovedNode(DriveNode $driveNode, DriveNode $targetFolderNode, string $newName, string $previousPath, ?string $workingCopyKey): void
    {
        $previousSystemFolderName = (bool)$driveNode->isSystem ? $this->findSystemFolderNameOf($driveNode) : null;
        $previousParentNodeId = (int)$driveNode->parentNodeId;
        $driveNode->parentNodeId = (int)$targetFolderNode->id;
        $driveNode->name = $newName;
        $driveNode->nameSlot = $newName;
        $driveNode->nameFolded = DriveNode::foldName($newName);
        // a move is no change of the file: its last change (`updated`, the expiry clock of a system folder) is kept
        $lastChangeBeforeMove = $this->findLastChangeOfNodeForUpdate($driveNode);
        $driveNode->updatePartialIgnoringRights('parentNodeId', 'name', 'nameSlot', 'nameFolded');
        $isExpiryRestarted = false;
        $isSystemTarget = $this->isSystemLocation($targetFolderNode, $newName, $driveNode->isFolder());
        if (!(bool)$driveNode->isSystem && $isSystemTarget) {
            $this->markSubtreeAsSystem($driveNode);
        } elseif ((bool)$driveNode->isSystem && !$isSystemTarget) {
            $this->unmarkSubtreeLeavingSystemFolder($driveNode);
        } elseif ((bool)$driveNode->isSystem && $this->isContentScannedAt($driveNode)) {
            // from a system folder without the scan into one with it (`work/` → `.agent/`): the unscanned content is scanned now
            $this->requeueUnscannedBlobsOfNodes($this->findSubtreeNodeIds($driveNode));
        }
        if ($isSystemTarget) {
            $systemFolderName = $this->findSystemFolderNameOf($driveNode);
            $driveSystemFolderSettings = $systemFolderName !== null ? DriveSystemFolderSettingsList::fromConfig()->findByName($systemFolderName) : null;
            if ($driveSystemFolderSettings?->expiryDays !== null && $systemFolderName !== $previousSystemFolderName) {
                // entered a system folder with an expiry (from outside, or from another system folder): its age there starts now
                $this->restartSystemFolderExpiryOfSubtree($driveNode);
                $isExpiryRestarted = true;
            }
        }
        if (!$isExpiryRestarted) {
            $this->restoreLastChangeOfNode($driveNode, $lastChangeBeforeMove);
        }
        if ($previousParentNodeId !== (int)$targetFolderNode->id) {
            $this->adjustChildCount($previousParentNodeId, -1);
            $this->adjustChildCount((int)$targetFolderNode->id, 1);
        }
        $eventType = $previousParentNodeId === (int)$targetFolderNode->id ? DriveChangeEvent::EVENT_RENAMED : DriveChangeEvent::EVENT_MOVED;
        $this->getDriveChangesService()->recordChange($driveNode, $eventType, path: $this->buildPath($driveNode), previousPath: $previousPath, workingCopyKey: $workingCopyKey);
    }

    /**
     * The stored last change of a node (`updated`, null for a row that never had one), its row locked for the write that
     * follows. Read before a write of the framework that is no change of the node (a move, a rename): every framework
     * write sets `updated` to its own time, {@see restoreLastChangeOfNode()} puts the stored one back.
     */
    protected function findLastChangeOfNodeForUpdate(DriveNode $driveNode): ?string
    {
        $lastChange = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "updated" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "id" = ? FOR NO KEY UPDATE',
            [(int)$driveNode->id]
        );
        return is_string($lastChange) ? $lastChange : null;
    }

    /**
     * Writes back the last change of a node read by {@see findLastChangeOfNodeForUpdate()} after a write that is no
     * change of it: a move or rename keeps the node's `updated`, and with it the expiry clock of a system folder
     * ({@see DriveMaintenanceService::expireSystemFolderFiles()}: unchanged for `expiryDays`), the `modifiedFrom` /
     * `modifiedTo` filters and the order by last change. Only a move INTO a system folder with an expiry restarts the
     * clock ({@see restartSystemFolderExpiryOfSubtree()}).
     */
    protected function restoreLastChangeOfNode(DriveNode $driveNode, ?string $lastChange): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveNodeModel::getTableName() . '" SET "updated" = ? WHERE "id" = ?',
            [$lastChange, (int)$driveNode->id]
        );
        DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveNode::class, (int)$driveNode->id);
    }

    /**
     * Restarts the expiry clock of a node and everything below it that entered a system folder with an expiry
     * (`systemFolders.<name>.expiryDays`, e.g. `work/`): their `updated` is set
     * to now, because the folder's expiry ({@see DriveMaintenanceService::expireSystemFolderFiles()}) counts from a
     * file's last change, `COALESCE(updated, created)`. Without it an old file moved into `work/` would be trashed by
     * the next maintenance run instead of after the folder's `expiryDays`.
     */
    public function restartSystemFolderExpiryOfSubtree(DriveNode $driveNode): void
    {
        $tableName = DBDriveNodeModel::getTableName();
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'WITH RECURSIVE "subtree" AS (
                 SELECT "id" FROM "' . $tableName . '" WHERE "id" = :nodeId
                 UNION ALL
                 SELECT "child"."id" FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
             )
             UPDATE "' . $tableName . '" "entered" SET "updated" = NOW() FROM "subtree" WHERE "entered"."id" = "subtree"."id"',
            ['nodeId' => (int)$driveNode->id]
        );
        DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveNode::class, (int)$driveNode->id);
        DoctrineEntityRegistry::getInstance()->forgetSetsOfRepoClass(DBDriveNodes::class);
    }

    /**
     * Replaces tags and/or the description of a node.
     *
     * @param string[]|null $tags
     */
    public function updateMetadata(DriveNode $driveNode, ?array $tags, ?string $description): DriveNode
    {
        static::requireNodeNotLockedByTransfer($driveNode);
        $this->requireWriteRight($driveNode);
        $changedProperties = [];
        if ($tags !== null) {
            $driveNode->setTagList($tags);
            $changedProperties[] = 'tags';
        }
        if ($description !== null) {
            $driveNode->description = trim($description) !== '' ? mb_substr(trim($description), 0, 2000) : null;
            $changedProperties[] = 'description';
        }
        if ($changedProperties !== []) {
            $driveNode->updatePartialIgnoringRights(...$changedProperties);
            $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_METADATA, path: $this->buildPath($driveNode));
        }
        return $driveNode;
    }

    /**
     * Moves a node to the trash; a folder takes its live descendants along (restored with it). The name slot frees.
     *
     * @throws BadRequestException
     */
    public function trashNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        static::requireNodeNotLockedByTransfer($driveNode);
        $this->requireWriteRight($driveNode);
        if ($driveNode->isRoot()) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_ROOT_FOLDER, 'The root folder cannot be trashed.');
        }
        if ($driveNode->isTrashed()) {
            return $driveNode;
        }
        $path = $this->buildPath($driveNode);
        $trashedCounts = new DriveNodeCounts();
        // the folder first, then the node rows: the order of every write that claims or frees a name in it
        $this->lockFoldersForNameClaim([(int)$driveNode->parentNodeId]);
        $this->markTrashed($driveNode, null, $trashedCounts);
        $this->adjustChildCount((int)$driveNode->parentNodeId, -1);
        $this->getDriveSpacesService()->adjustCounters((int)$driveNode->driveSpaceId, -$trashedCounts->fileCount, -$trashedCounts->folderCount);
        $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_TRASHED, path: $path, workingCopyKey: $workingCopyKey);
        return $driveNode;
    }

    /**
     * Restores a trashed node (and what was trashed with it) to its folder; under a new name when the old one is taken,
     * and to the root when its folder is gone.
     *
     * Locks in the order of a move ({@see writeMovedNode()}), so a move and a restore over nodes sharing a blob never
     * wait for each other in a circle: the folder it comes back into ({@see lockFolderForNameClaim()}), the node rows
     * ({@see writeRestoredNodeRows()}, with the unmark of a node
     * leaving its system folder), then the blobs to scan in the order of their ids
     * ({@see applyScanDecisionToRestoredNode()}), then the folder's child count, the space's counters and the change.
     *
     * @throws BadRequestException
     */
    public function restoreNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        $this->requireWriteRight($driveNode);
        if (!$driveNode->isTrashed()) {
            return $driveNode;
        }
        $restoredCounts = new DriveNodeCounts();
        $parentNode = $this->writeRestoredNodeRows($driveNode, $restoredCounts);
        $this->applyScanDecisionToRestoredNode($driveNode, $parentNode);
        $this->writeCountersAndChangeOfRestoredNode($driveNode, $restoredCounts, $workingCopyKey);
        return $driveNode;
    }

    /**
     * The node rows of a restore: the node (and what was trashed with it) back under its folder, or under the root when
     * its folder is gone, with a free name; counts what came back into `$restoredCounts`. Returns the folder it lies in.
     *
     * @throws BadRequestException
     */
    protected function writeRestoredNodeRows(DriveNode $driveNode, DriveNodeCounts $restoredCounts): ?DriveNode
    {
        $parentNode = $this->find((int)$driveNode->parentNodeId, false);
        if (!$parentNode instanceof DriveNode || $parentNode->isTrashed()) {
            $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
            $parentNode = $this->findRootNode($driveSpace);
            $driveNode->parentNodeId = (int)$parentNode?->id;
        }
        if ($parentNode instanceof DriveNode) {
            $this->lockFolderForNameClaim($parentNode);
        }
        $restoredName = $this->findFreeName($parentNode, (string)$driveNode->name);
        $this->markRestored($driveNode, (int)$driveNode->id, $restoredName, $restoredCounts);
        return $parentNode;
    }

    /** The rows a restore changes after its node rows and blobs: the folder's child count, the space's counters, the change event */
    protected function writeCountersAndChangeOfRestoredNode(DriveNode $driveNode, DriveNodeCounts $restoredCounts, ?string $workingCopyKey): void
    {
        $this->adjustChildCount((int)$driveNode->parentNodeId, 1);
        $this->getDriveSpacesService()->adjustCounters((int)$driveNode->driveSpaceId, $restoredCounts->fileCount, $restoredCounts->folderCount);
        $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_RESTORED, path: $this->buildPath($driveNode), workingCopyKey: $workingCopyKey);
    }

    /**
     * The scan decision of an ingest, applied to a node that came back from the trash, as a move applies it: restored
     * out of its system folder (to the root, because that folder is in the trash) it loses `isSystem` with its subtree
     * and what has no scan record is scanned ({@see unmarkSubtreeLeavingSystemFolder()}); restored where content is
     * scanned (an ordinary folder, `.agent/`) every blob of its subtree without a scan record is scanned
     * ({@see requeueUnscannedBlobsOfNodes()}: a blob of 0.4.0 the trash kept out of the maintenance's pass); restored
     * into a system folder without the scan (`work/`) nothing changes. Runs right after the node rows
     * ({@see writeRestoredNodeRows()}) and before the counters, as a move does. The ingest is sent after the commit.
     */
    protected function applyScanDecisionToRestoredNode(DriveNode $driveNode, ?DriveNode $parentNode): void
    {
        $this->requeueUnscannedBlobsOfNodes($this->writeScanDecisionOfRestoredNode($driveNode, $parentNode));
    }

    /**
     * The node rows of {@see applyScanDecisionToRestoredNode()} (the unmark of a node restored out of its system folder)
     * and the ids of the nodes whose blobs without a scan record go back into the scan; locks no blob.
     *
     * @return int[]
     */
    protected function writeScanDecisionOfRestoredNode(DriveNode $driveNode, ?DriveNode $parentNode): array
    {
        $isSystemTarget = $parentNode instanceof DriveNode && $this->isSystemLocation($parentNode, (string)$driveNode->name, $driveNode->isFolder());
        if ((bool)$driveNode->isSystem && !$isSystemTarget) {
            return $this->writeUnmarkOfSubtreeLeavingSystemFolder($driveNode);
        }
        if ($this->isContentScannedAt($driveNode)) {
            return $this->findSubtreeNodeIds($driveNode);
        }
        return [];
    }

    /** The name, or `name (2).ext`, `name (3).ext` … when it is taken in the folder */
    public function findFreeName(?DriveNode $folderNode, string $name): string
    {
        if ($folderNode === null || $this->findChildByName($folderNode, $name) === null) {
            return $name;
        }
        $extensionPosition = strrpos($name, '.');
        $baseName = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, 0, $extensionPosition) : $name;
        $extension = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, $extensionPosition) : '';
        for ($counter = 2; $counter < 1000; $counter++) {
            $candidateName = $baseName . ' (' . $counter . ')' . $extension;
            if ($this->findChildByName($folderNode, $candidateName) === null) {
                return $candidateName;
            }
        }
        return $baseName . ' (' . bin2hex(random_bytes(3)) . ')' . $extension;
    }

    /**
     * Live nodes of the given spaces whose folded name contains EVERY word of the folded query (in any order), files
     * before folders, then by name.
     *
     * @param int[] $driveSpaceIds
     */
    public function searchNodesByName(array $driveSpaceIds, string $query, int $limit = 50, bool $includeSystem = false): DriveNodes
    {
        $foldedQuery = DriveNode::foldName($query);
        if ($driveSpaceIds === [] || $foldedQuery === '') {
            return new DriveNodes();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId IN (:driveSpaceIds)")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->andWhere("{$alias}.parentNodeId IS NOT NULL")
            ->setParameter('driveSpaceIds', array_values(array_map('intval', $driveSpaceIds)))
            ->setMaxResults(max(1, min(200, $limit)));
        static::applyNameSearch($queryBuilder, $alias, $foldedQuery);
        if (!$includeSystem) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        }
        $driveNodes = $repoClass->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /** @var int The words of a name search that are matched; further words are ignored */
    public const int MAX_NAME_SEARCH_WORDS = 8;

    /**
     * The name condition and the order of {@see searchNodesByName()}: one LIKE per word of the folded query, all of
     * them required, and files (`FILE`) before folders (`FOLDER`) before links, then by name. Each LIKE runs on the
     * expression of the trigram index on `nameFolded` ({@see applyFoldedNameContains()}), so an inner word (`port` in
     * `report`) is found by the index, not by a scan.
     */
    public static function applyNameSearch(DoctrineQueryBuilder $queryBuilder, string $alias, string $foldedQuery): void
    {
        $words = array_slice(array_values(array_unique(array_filter(explode(' ', $foldedQuery), static fn (string $word): bool => $word !== ''))), 0, static::MAX_NAME_SEARCH_WORDS);
        foreach ($words as $index => $word) {
            static::applyFoldedNameContains($queryBuilder, $alias, $word, 'foldedQueryWord' . $index);
        }
        // the node types sort FILE, FOLDER, LINK
        $queryBuilder->orderBy("{$alias}.nodeType", 'ASC')
            ->addOrderBy("{$alias}.nameSlot", 'ASC');
    }

    /**
     * `nameFolded` contains `$foldedText` (a folded word or phrase): `DRIVE_FOLDED_NAME(nameFolded) LIKE
     * DRIVE_FOLDED_NAME('%text%')`, the expression of the trigram index on the column (PostgreSQL `gin_trgm_ops`
     * over `ddd_fold(nameFolded) COLLATE "C"`), with `%`, `_` and the backslash of the text escaped.
     */
    public static function applyFoldedNameContains(DoctrineQueryBuilder $queryBuilder, string $alias, string $foldedText, string $parameterName): void
    {
        DriveDqlFunctions::register($queryBuilder->getEntityManager()->getConfiguration());
        $queryBuilder->andWhere("DRIVE_FOLDED_NAME({$alias}.nameFolded) LIKE DRIVE_FOLDED_NAME(:{$parameterName})")
            ->setParameter($parameterName, '%' . addcslashes($foldedText, '%_\\') . '%');
    }

    /**
     * One page of a file list: a folder or the whole space, filtered by name, families, creation and change window,
     * creator and node ids, in one of the orders of {@see DriveNodeListQuery::ORDER_BY_VALUES} (folders first; the id
     * breaks every tie, so the offset pages of an unchanged list never repeat or skip a node). A plain folder listing in
     * the default order is {@see findChildren()} with its keyset cursor; everything else pages by `offset`.
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findNodesByListQuery(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery, ?string $cursor = null): DriveNodes
    {
        $limit = max(1, min(self::MAX_LIST_LIMIT, $driveNodeListQuery->limit));
        if ($driveNodeListQuery->isPlainFolderListing()) {
            $folderNode = $driveNodeListQuery->folderNodeId !== null
                ? $this->findNodeOfSpace($driveSpace, $driveNodeListQuery->folderNodeId)
                : $this->findRootNode($driveSpace);
            if ($folderNode === null || !$folderNode->isFolder()) {
                throw new NotFoundException('Folder not found.');
            }
            return $this->findChildren($folderNode, $cursor, $limit, $driveNodeListQuery->includeSystem);
        }
        static::requireValidListQuery($driveNodeListQuery);
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $this->buildListQueryBuilder($driveSpace, $driveNodeListQuery);
        $alias = $repoClass::getBaseModelAlias();
        $this->applyFoldersFirstOrder($queryBuilder, $alias);
        static::applyListOrder($queryBuilder, $alias, $driveNodeListQuery);
        $queryBuilder->setFirstResult(static::parseOffsetCursor($cursor) ?? max(0, $driveNodeListQuery->offset))
            ->setMaxResults($limit);
        $driveNodes = $repoClass->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /**
     * The query of a list without order and page: the folder (or the whole space with `recursive`), system nodes,
     * name, families, kinds, creation and change window, creator, size, tags and node ids of the list query. The nodes
     * carry the base model alias of the set repository (`getEntitySetRepoClassInstance()::getBaseModelAlias()`).
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function buildListQueryBuilder(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery): DoctrineQueryBuilder
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        DriveDqlFunctions::register($queryBuilder->getEntityManager()->getConfiguration());
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->setParameter('driveSpaceId', (int)$driveSpace->id);
        if ($driveNodeListQuery->isRecursive && $driveNodeListQuery->folderNodeId !== null) {
            // the subtree of the folder: every node below it (the folder itself is not listed)
            $queryBuilder->andWhere("{$alias}.parentNodeId IN (:recursiveFolderNodeIds)")
                ->setParameter('recursiveFolderNodeIds', $this->findFolderSubtreeIds($driveSpace, $driveNodeListQuery->folderNodeId));
        } elseif ($driveNodeListQuery->isRecursive) {
            $queryBuilder->andWhere("{$alias}.parentNodeId IS NOT NULL");
        } else {
            $folderNode = $driveNodeListQuery->folderNodeId !== null
                ? $this->findNodeOfSpace($driveSpace, $driveNodeListQuery->folderNodeId)
                : $this->findRootNode($driveSpace);
            if ($folderNode === null || !$folderNode->isFolder()) {
                throw new NotFoundException('Folder not found.');
            }
            $queryBuilder->andWhere("{$alias}.parentNodeId = :parentNodeId")->setParameter('parentNodeId', (int)$folderNode->id);
        }
        if (!$driveNodeListQuery->includeSystem) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        }
        $foldedQuery = $driveNodeListQuery->nameQuery !== null ? DriveNode::foldName($driveNodeListQuery->nameQuery) : '';
        if ($foldedQuery !== '') {
            static::applyFoldedNameContains($queryBuilder, $alias, $foldedQuery, 'foldedQuery');
        }
        static::applyFamiliesFilter($queryBuilder, $alias, $driveNodeListQuery->findFamilies());
        static::applyKindsFilter($queryBuilder, $alias, $driveNodeListQuery->kinds);
        static::applyOriginsFilter($queryBuilder, $alias, $driveNodeListQuery->origins, !$driveNodeListQuery->isRecursive);
        static::applyCreationFilters($queryBuilder, $alias, $driveNodeListQuery);
        static::applySearchFilters(
            $queryBuilder,
            $alias,
            $driveNodeListQuery,
            $driveNodeListQuery->belowFolderNodeId !== null ? $this->findFolderSubtreeIds($driveSpace, $driveNodeListQuery->belowFolderNodeId) : []
        );
        if ($driveNodeListQuery->driveNodeIds !== []) {
            $queryBuilder->andWhere("{$alias}.id IN (:listedDriveNodeIds)")->setParameter('listedDriveNodeIds', array_values(array_map('intval', $driveNodeListQuery->driveNodeIds)));
        }
        return $queryBuilder;
    }

    /**
     * C19: how many files of each family the list of the query holds under every filter except its families (`family`,
     * `families`), plus its files and folders: the numbers next to the type filter of a file list. One aggregate query
     * over the same conditions as the list ({@see buildListQueryBuilder()}); the family conditions are those of the
     * family filter, so a family's count is exactly what the list shows with that family alone.
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findFamilyCounts(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery): DriveFamilyCounts
    {
        $countQuery = clone $driveNodeListQuery;
        $countQuery->family = null;
        $countQuery->families = [];
        $countQuery->orderBy = DriveNodeListQuery::ORDER_BY_NAME;
        $countQuery->uploaderOrder = [];
        static::requireValidListQuery($countQuery);
        $queryBuilder = $this->buildListQueryBuilder($driveSpace, $countQuery);
        $alias = $this->getEntitySetRepoClassInstance()::getBaseModelAlias();
        $queryBuilder->select("SUM(CASE WHEN {$alias}.nodeType = :countFolderNodeType THEN 1 ELSE 0 END) AS folderCount")
            ->setParameter('countFolderNodeType', DriveNode::NODE_TYPE_FOLDER);
        foreach (DriveFileFamily::FAMILIES as $familyIndex => $family) {
            $queryBuilder->addSelect('SUM(CASE WHEN ' . static::buildFamilyCondition($queryBuilder, $alias, $family, 'count' . $familyIndex) . " THEN 1 ELSE 0 END) AS family{$familyIndex}");
        }
        $row = $queryBuilder->getQuery()->getArrayResult()[0] ?? [];
        $driveFamilyCounts = new DriveFamilyCounts();
        $driveFamilyCounts->setFolderCount((int)($row['folderCount'] ?? 0));
        foreach (DriveFileFamily::FAMILIES as $familyIndex => $family) {
            $count = (int)($row['family' . $familyIndex] ?? 0);
            $driveFamilyCount = DriveFamilyCount::create($family, $count);
            $driveFamilyCounts->add($driveFamilyCount);
        }
        return $driveFamilyCounts;
    }

    /**
     * The checks of a list query before it is run: known families and order, at most {@see DriveNodeListQuery::MAX_NODE_IDS}
     * node ids and {@see DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS} keys of `uploaderOrder`.
     *
     * @throws BadRequestException
     */
    public static function requireValidListQuery(DriveNodeListQuery $driveNodeListQuery): void
    {
        $unknownFamilies = array_values(array_diff($driveNodeListQuery->findFamilies(), static::FILTERABLE_FAMILIES));
        if ($unknownFamilies !== []) {
            throw new BadRequestException(sprintf('Unknown file family "%s"; one of %s.', $unknownFamilies[0], implode(', ', static::FILTERABLE_FAMILIES)));
        }
        if (!in_array($driveNodeListQuery->orderBy, DriveNodeListQuery::ORDER_BY_VALUES, true)) {
            throw new BadRequestException(sprintf('Unknown order "%s"; one of %s.', $driveNodeListQuery->orderBy, implode(', ', DriveNodeListQuery::ORDER_BY_VALUES)));
        }
        if (count($driveNodeListQuery->driveNodeIds) > DriveNodeListQuery::MAX_NODE_IDS) {
            throw new BadRequestException(sprintf('At most %d node ids per list.', DriveNodeListQuery::MAX_NODE_IDS));
        }
        if (count($driveNodeListQuery->uploaderOrder) > DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS) {
            throw new BadRequestException(sprintf('At most %d principal keys in uploaderOrder.', DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS));
        }
    }

    /**
     * The creation window (whole days) and the creator: `createdByPrincipalKey` (`createdByMe`) and
     * `uploadedByPrincipalKey` (the uploader filter); both given, a node must match both.
     */
    public static function applyCreationFilters(DoctrineQueryBuilder $queryBuilder, string $alias, DriveNodeListQuery $driveNodeListQuery): void
    {
        if ($driveNodeListQuery->createdFrom !== null) {
            $queryBuilder->andWhere("{$alias}.created >= :createdFrom")->setParameter('createdFrom', $driveNodeListQuery->buildStoredStartOfDay($driveNodeListQuery->createdFrom));
        }
        if ($driveNodeListQuery->createdTo !== null) {
            $queryBuilder->andWhere("{$alias}.created <= :createdTo")->setParameter('createdTo', $driveNodeListQuery->buildStoredEndOfDay($driveNodeListQuery->createdTo));
        }
        if ($driveNodeListQuery->createdByPrincipalKey !== null) {
            $queryBuilder->andWhere("{$alias}.createdByPrincipalKey = :createdByPrincipalKey")->setParameter('createdByPrincipalKey', $driveNodeListQuery->createdByPrincipalKey);
        }
        if ($driveNodeListQuery->uploadedByPrincipalKey !== null) {
            $queryBuilder->andWhere("{$alias}.createdByPrincipalKey = :uploadedByPrincipalKey")->setParameter('uploadedByPrincipalKey', $driveNodeListQuery->uploadedByPrincipalKey);
        }
    }

    /**
     * The order of a list after the folders-first rank: the chosen key in the chosen direction, then (for the keys that
     * group: kind, extension, status, uploader) the name in natural order ascending, last the id. Names sort naturally
     * (`DRIVE_NATURAL`: case and accents do not matter, "Datei 2" before "Datei 10").
     */
    public static function applyListOrder(DoctrineQueryBuilder $queryBuilder, string $alias, DriveNodeListQuery $driveNodeListQuery): void
    {
        $orderDirection = strtolower($driveNodeListQuery->orderDirection) === DriveNodeListQuery::DIRECTION_DESC ? 'DESC' : 'ASC';
        $queryBuilder->addSelect("DRIVE_NATURAL({$alias}.name) AS HIDDEN naturalName");
        switch ($driveNodeListQuery->orderBy) {
            case DriveNodeListQuery::ORDER_BY_CREATED:
                $queryBuilder->addOrderBy("{$alias}.created", $orderDirection)->addOrderBy("{$alias}.id", $orderDirection);
                return;
            case DriveNodeListQuery::ORDER_BY_UPDATED:
                $queryBuilder->addSelect("COALESCE({$alias}.updated, {$alias}.created) AS HIDDEN updatedOrCreated")
                    ->addOrderBy('updatedOrCreated', $orderDirection)->addOrderBy("{$alias}.id", $orderDirection);
                return;
            case DriveNodeListQuery::ORDER_BY_SIZE:
                $queryBuilder->addOrderBy("{$alias}.sizeBytes", $orderDirection)->addOrderBy("{$alias}.id", $orderDirection);
                return;
            case DriveNodeListQuery::ORDER_BY_KIND:
                $queryBuilder->addSelect(static::buildFamilyRankExpression($queryBuilder, $alias) . ' AS HIDDEN familyRank')
                    ->addSelect("DRIVE_EXTENSION({$alias}.name) AS HIDDEN fileExtension")
                    ->addOrderBy('familyRank', $orderDirection)
                    ->addOrderBy('fileExtension', $orderDirection);
                break;
            case DriveNodeListQuery::ORDER_BY_EXTENSION:
                $queryBuilder->addSelect("DRIVE_EXTENSION({$alias}.name) AS HIDDEN fileExtension")
                    ->addOrderBy('fileExtension', $orderDirection);
                break;
            case DriveNodeListQuery::ORDER_BY_STATUS:
                $queryBuilder->addSelect('(' . static::buildStatusRankSubselect($queryBuilder, $alias) . ') AS HIDDEN statusRank')
                    ->addOrderBy('statusRank', $orderDirection);
                break;
            case DriveNodeListQuery::ORDER_BY_UPLOADER:
                $queryBuilder->addSelect(static::buildUploaderRankExpression($queryBuilder, $alias, $driveNodeListQuery->uploaderOrder) . ' AS HIDDEN uploaderRank')
                    ->addSelect("COALESCE({$alias}.createdByPrincipalKey, '') AS HIDDEN uploaderKey")
                    ->addOrderBy('uploaderRank', $orderDirection)
                    ->addOrderBy('uploaderKey', $orderDirection);
                break;
            default:
                $queryBuilder->addOrderBy('naturalName', $orderDirection)->addOrderBy("{$alias}.id", $orderDirection);
                return;
        }
        $queryBuilder->addOrderBy('naturalName', 'ASC')->addOrderBy("{$alias}.id", 'ASC');
    }

    /**
     * `CASE` rank of a node's family in {@see DriveFileFamily::FAMILIES} order (folders and links: after OTHER; they
     * come first anyway by the folder rank)
     */
    public static function buildFamilyRankExpression(DoctrineQueryBuilder $queryBuilder, string $alias): string
    {
        $whens = [];
        foreach (DriveFileFamily::FAMILIES as $familyIndex => $family) {
            if ($family === DriveFileFamily::FAMILY_OTHER) {
                continue;
            }
            $whens[] = 'WHEN ' . static::buildFamilyCondition($queryBuilder, $alias, $family, 'rank' . $familyIndex) . " THEN {$familyIndex}";
        }
        $otherRank = (int)array_search(DriveFileFamily::FAMILY_OTHER, DriveFileFamily::FAMILIES, true);
        $queryBuilder->setParameter('rankFileNodeType', DriveNode::NODE_TYPE_FILE);
        return 'CASE ' . implode(' ', $whens) . " WHEN {$alias}.nodeType = :rankFileNodeType THEN {$otherRank} ELSE " . ($otherRank + 1) . ' END';
    }

    /**
     * Subselect: the rank of the scan status of what a file shows (its current version, else its latest), by
     * {@see STATUS_ORDER_RANKS}; null for folders and links. No join: the list keeps its single-root shape.
     */
    public static function buildStatusRankSubselect(DoctrineQueryBuilder $queryBuilder, string $alias): string
    {
        $versionModelClass = DBDriveFileVersion::BASE_ORM_MODEL;
        $blobModelClass = DBDriveBlob::BASE_ORM_MODEL;
        $whens = [];
        foreach (static::STATUS_ORDER_RANKS as $state => $rank) {
            if ($state === DriveBlob::STATE_BLOCKED) {
                $whens[] = 'WHEN statusBlob.state = :statusStateBlocked AND statusBlob.stateReasonCode IN (:statusPolicyReasonCodes) THEN ' . static::STATUS_ORDER_RANK_BLOCKED_BY_POLICY;
                $queryBuilder->setParameter('statusStateBlocked', DriveBlob::STATE_BLOCKED)
                    ->setParameter('statusPolicyReasonCodes', [DriveBlob::STATE_REASON_CODE_TYPE_POLICY, DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE]);
            }
            $whens[] = "WHEN statusBlob.state = :statusState{$rank}" . strtolower(str_replace('_', '', $state)) . " THEN {$rank}";
            $queryBuilder->setParameter('statusState' . $rank . strtolower(str_replace('_', '', $state)), $state);
        }
        return "SELECT CASE " . implode(' ', $whens) . " ELSE 2 END FROM {$versionModelClass} statusVersion, {$blobModelClass} statusBlob"
            . " WHERE statusVersion.id = COALESCE({$alias}.currentVersionId, {$alias}.latestVersionId) AND statusBlob.id = statusVersion.driveBlobId";
    }

    /**
     * `CASE` rank of a node's creator in the host's `uploaderOrder` (0, 1, …); a creator the host did not list ranks
     * after them (then by principal key), a node without creator last.
     *
     * @param string[] $uploaderOrder
     */
    public static function buildUploaderRankExpression(DoctrineQueryBuilder $queryBuilder, string $alias, array $uploaderOrder): string
    {
        $uploaderOrder = array_values(array_unique(array_filter(array_map('strval', $uploaderOrder), static fn(string $principalKey): bool => $principalKey !== '')));
        $whens = ["WHEN {$alias}.createdByPrincipalKey IS NULL THEN " . (count($uploaderOrder) + 1)];
        foreach ($uploaderOrder as $uploaderIndex => $principalKey) {
            $whens[] = "WHEN {$alias}.createdByPrincipalKey = :uploaderOrderKey{$uploaderIndex} THEN {$uploaderIndex}";
            $queryBuilder->setParameter('uploaderOrderKey' . $uploaderIndex, $principalKey);
        }
        return 'CASE ' . implode(' ', $whens) . ' ELSE ' . count($uploaderOrder) . ' END';
    }

    /**
     * One page of a search over several spaces in ONE query (the caller passes only spaces the account reads): every
     * live node below the roots (system nodes only in the spaces of `$includeSystemOfSpaceIds`) whose folded name holds
     * every word of the query, narrowed by family,
     * kinds, creation and change window, size range and tags of the list query (a folder only with ONE space: its
     * subtree; with several spaces it is refused); files before folders, then by name; offset pages (`offset`, `limit`).
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds the spaces whose system nodes (`work/`, `.agent/`) are searched too
     * @throws BadRequestException
     */
    public function findNodesOfSpacesByListQuery(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds = []): DriveNodes
    {
        $queryBuilder = $this->buildSpacesListQueryBuilder($driveSpaceIds, $driveNodeListQuery, $includeSystemOfSpaceIds);
        if ($queryBuilder === null) {
            return new DriveNodes();
        }
        $alias = $this->getEntitySetRepoClassInstance()::getBaseModelAlias();
        $queryBuilder->addOrderBy("{$alias}.id", 'ASC')
            ->setFirstResult(max(0, $driveNodeListQuery->offset))
            ->setMaxResults(max(1, min(self::MAX_LIST_LIMIT, $driveNodeListQuery->limit)));
        $driveNodes = $this->getEntitySetRepoClassInstance()->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /**
     * How many nodes {@see findNodesOfSpacesByListQuery()} finds over all its pages (one COUNT query on the same
     * conditions; offset and limit ignored): the counter of a place
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @throws BadRequestException
     */
    public function countNodesOfSpacesByListQuery(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds = []): int
    {
        $queryBuilder = $this->buildSpacesListQueryBuilder($driveSpaceIds, $driveNodeListQuery, $includeSystemOfSpaceIds);
        if ($queryBuilder === null) {
            return 0;
        }
        $alias = $this->getEntitySetRepoClassInstance()::getBaseModelAlias();
        $queryBuilder->select("COUNT({$alias}.id)")->resetDQLPart('orderBy');
        return (int)$queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * The query of {@see findNodesOfSpacesByListQuery()} without order tail and page; null without spaces
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @throws BadRequestException
     */
    protected function buildSpacesListQueryBuilder(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds): ?DoctrineQueryBuilder
    {
        if ($driveSpaceIds === []) {
            return null;
        }
        $belowFolderNodeIds = [];
        if ($driveNodeListQuery->belowFolderNodeId !== null) {
            // a folder narrows the search of ONE space (the content search of a space below a folder)
            if (count(array_unique(array_map('intval', $driveSpaceIds))) !== 1) {
                throw new BadRequestException('A search over several spaces takes no folder.');
            }
            $belowFolderNodeIds = $this->findFolderSubtreeIdsOfSpaceId((int)array_values($driveSpaceIds)[0], $driveNodeListQuery->belowFolderNodeId);
        }
        $unknownFamilies = array_values(array_diff($driveNodeListQuery->findFamilies(), static::FILTERABLE_FAMILIES));
        if ($unknownFamilies !== []) {
            throw new BadRequestException(sprintf('Unknown file family "%s"; one of %s.', $unknownFamilies[0], implode(', ', static::FILTERABLE_FAMILIES)));
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId IN (:driveSpaceIds)")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->andWhere("{$alias}.parentNodeId IS NOT NULL")
            ->setParameter('driveSpaceIds', array_values(array_unique(array_map('intval', $driveSpaceIds))));
        $includeSystemOfSpaceIds = array_values(array_intersect(array_unique(array_map('intval', $includeSystemOfSpaceIds)), array_map('intval', $driveSpaceIds)));
        if ($includeSystemOfSpaceIds === []) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        } else {
            $queryBuilder->andWhere("({$alias}.isSystem = :isSystem OR {$alias}.driveSpaceId IN (:includeSystemOfSpaceIds))")
                ->setParameter('isSystem', false)
                ->setParameter('includeSystemOfSpaceIds', $includeSystemOfSpaceIds);
        }
        $foldedQuery = $driveNodeListQuery->nameQuery !== null ? DriveNode::foldName($driveNodeListQuery->nameQuery) : '';
        if ($foldedQuery !== '') {
            static::applyNameSearch($queryBuilder, $alias, $foldedQuery);
        } else {
            // a search without words (filters only, e.g. "*.pdf"): files, folders, links, newest change first (a node
            // never changed by its creation), then by name
            $queryBuilder->addSelect("COALESCE({$alias}.updated, {$alias}.created) AS HIDDEN changedOrCreated")
                ->orderBy("{$alias}.nodeType", 'ASC')
                ->addOrderBy('changedOrCreated', 'DESC')
                ->addOrderBy("{$alias}.nameSlot", 'ASC');
        }
        static::applyFamiliesFilter($queryBuilder, $alias, $driveNodeListQuery->findFamilies());
        static::applyKindsFilter($queryBuilder, $alias, $driveNodeListQuery->kinds);
        static::applyOriginsFilter($queryBuilder, $alias, $driveNodeListQuery->origins, false);
        static::applyCreationFilters($queryBuilder, $alias, $driveNodeListQuery);
        static::applySearchFilters($queryBuilder, $alias, $driveNodeListQuery, $belowFolderNodeIds);
        if ($driveNodeListQuery->driveNodeIds !== []) {
            // only these nodes (the content search's acceptance of its candidates, the nodes of its hits)
            $queryBuilder->andWhere("{$alias}.id IN (:listedDriveNodeIds)")->setParameter('listedDriveNodeIds', array_values(array_map('intval', $driveNodeListQuery->driveNodeIds)));
        }
        return $queryBuilder;
    }

    /**
     * The kinds of a list query ({@see DriveSearchRequest::KINDS}) as one OR condition: FOLDER every folder, FILE every
     * file, a family kind the files of its families ({@see FAMILIES_BY_KIND}: TEXT takes TEXT and CODE). A provider's
     * native kind (GOOGLE_DOC …) lies in no space of ours: kinds of that sort alone match nothing.
     *
     * @param string[] $kinds
     */
    public static function applyKindsFilter(DoctrineQueryBuilder $queryBuilder, string $alias, array $kinds): void
    {
        $kindsCondition = static::buildKindsCondition($queryBuilder, $alias, $kinds, 'kind');
        if ($kindsCondition !== null) {
            $queryBuilder->andWhere($kindsCondition);
        }
    }

    /**
     * The condition of {@see applyKindsFilter()} on its own (for a count beside the filter); null without kinds, a
     * condition that matches nothing for provider-only kinds
     *
     * @param string[] $kinds
     */
    public static function buildKindsCondition(DoctrineQueryBuilder $queryBuilder, string $alias, array $kinds, string $parameterPrefix): ?string
    {
        if ($kinds === []) {
            return null;
        }
        $kindConditions = [];
        foreach (array_values(array_unique($kinds)) as $kindIndex => $kind) {
            if ($kind === DriveSearchRequest::KIND_FOLDER || $kind === DriveSearchRequest::KIND_FILE) {
                $kindConditions[] = "{$alias}.nodeType = :{$parameterPrefix}NodeType{$kindIndex}";
                $queryBuilder->setParameter($parameterPrefix . 'NodeType' . $kindIndex, $kind === DriveSearchRequest::KIND_FOLDER ? DriveNode::NODE_TYPE_FOLDER : DriveNode::NODE_TYPE_FILE);
                continue;
            }
            foreach (static::FAMILIES_BY_KIND[$kind] ?? [] as $familyIndex => $family) {
                $kindConditions[] = static::buildFamilyCondition($queryBuilder, $alias, $family, $parameterPrefix . $kindIndex . 'f' . $familyIndex);
            }
        }
        return $kindConditions !== [] ? '(' . implode(' OR ', $kindConditions) . ')' : "{$alias}.id IS NULL";
    }

    /**
     * The facets of a search in some spaces: hits per file family without the type filter (kinds, families), per
     * fixed period (`$recentPeriodWindows`) without the time filter, per space with every filter (only for several
     * spaces). One aggregate query for families and periods, one grouped query for the spaces. `$driveNodeListQuery`
     * is the search's list query; a content search passes its hits above the cut as `driveNodeIds` and no
     * `nameQuery`. The answer is the client's `DriveSearchFacets` (null when the installed client lacks it).
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     * @throws BadRequestException
     */
    public function findSearchFacetsOfSpaces(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery, array $includeSystemOfSpaceIds, DriveSearchDayWindows $recentPeriodWindows): ?DriveSearchFacets
    {
        if (!class_exists(DriveSearchFacets::class) || !class_exists(DriveSearchFacetValues::class)) {
            return null;
        }
        $driveSearchFacets = new DriveSearchFacets();
        $facetListQuery = clone $driveNodeListQuery;
        $facetListQuery->kinds = [];
        $facetListQuery->family = null;
        $facetListQuery->families = [];
        $facetListQuery->modifiedFrom = null;
        $facetListQuery->modifiedTo = null;
        $queryBuilder = $this->buildSpacesListQueryBuilder($driveSpaceIds, $facetListQuery, $includeSystemOfSpaceIds);
        if ($queryBuilder === null) {
            return $driveSearchFacets;
        }
        $alias = $this->getEntitySetRepoClassInstance()::getBaseModelAlias();
        $queryBuilder->resetDQLPart('orderBy');
        $changedExpression = "COALESCE({$alias}.updated, {$alias}.created)";
        $timeConditions = [];
        if ($driveNodeListQuery->modifiedFrom !== null) {
            $timeConditions[] = "{$changedExpression} >= :facetModifiedFrom";
            $queryBuilder->setParameter('facetModifiedFrom', $driveNodeListQuery->buildStoredStartOfDay($driveNodeListQuery->modifiedFrom));
        }
        if ($driveNodeListQuery->modifiedTo !== null) {
            $timeConditions[] = "{$changedExpression} <= :facetModifiedTo";
            $queryBuilder->setParameter('facetModifiedTo', $driveNodeListQuery->buildStoredEndOfDay($driveNodeListQuery->modifiedTo));
        }
        $typeConditions = [];
        $kindsCondition = static::buildKindsCondition($queryBuilder, $alias, $driveNodeListQuery->kinds, 'facetKind');
        if ($kindsCondition !== null) {
            $typeConditions[] = $kindsCondition;
        }
        $requestedFamilyConditions = [];
        foreach ($driveNodeListQuery->findFamilies() as $familyIndex => $family) {
            $requestedFamilyConditions[] = static::buildFamilyCondition($queryBuilder, $alias, $family, 'facetFamilyFilter' . $familyIndex);
        }
        if ($requestedFamilyConditions !== []) {
            $typeConditions[] = '(' . implode(' OR ', $requestedFamilyConditions) . ')';
        }
        $selects = [];
        foreach (DriveFileFamily::FAMILIES as $familyIndex => $family) {
            $selects[] = 'SUM(CASE WHEN ' . implode(' AND ', [static::buildFamilyCondition($queryBuilder, $alias, $family, 'facetFamily' . $familyIndex), ...$timeConditions]) . " THEN 1 ELSE 0 END) AS family{$familyIndex}";
        }
        $periodWindows = array_values($recentPeriodWindows->getElements());
        foreach ($periodWindows as $periodIndex => $driveSearchDayWindow) {
            // whole days of the caller's zone (the windows end today there), compared as stored times
            $queryBuilder->setParameter('facetPeriodFrom' . $periodIndex, $driveNodeListQuery->buildStoredStartOfDay($driveSearchDayWindow->firstDay))
                ->setParameter('facetPeriodTo' . $periodIndex, $driveNodeListQuery->buildStoredEndOfDay($driveSearchDayWindow->lastDay));
            $periodConditions = ["{$changedExpression} >= :facetPeriodFrom{$periodIndex}", "{$changedExpression} <= :facetPeriodTo{$periodIndex}", ...$typeConditions];
            $selects[] = 'SUM(CASE WHEN ' . implode(' AND ', $periodConditions) . " THEN 1 ELSE 0 END) AS period{$periodIndex}";
        }
        $queryBuilder->select(array_shift($selects));
        foreach ($selects as $select) {
            $queryBuilder->addSelect($select);
        }
        $row = $queryBuilder->getQuery()->getArrayResult()[0] ?? [];
        $driveSearchFacets->families = new DriveSearchFacetValues();
        foreach (DriveFileFamily::FAMILIES as $familyIndex => $family) {
            $count = (int)($row['family' . $familyIndex] ?? 0);
            if ($count > 0) {
                $driveSearchFacetValue = DriveSearchFacetValue::create($family, $count);
                $driveSearchFacets->families->add($driveSearchFacetValue);
            }
        }
        if (property_exists($driveSearchFacets, 'recentPeriods')) {
            $driveSearchFacets->recentPeriods = new DriveSearchFacetValues();
            foreach ($periodWindows as $periodIndex => $driveSearchDayWindow) {
                $driveSearchFacetValue = DriveSearchFacetValue::create((string)$driveSearchDayWindow->period, (int)($row['period' . $periodIndex] ?? 0));
                $driveSearchFacets->recentPeriods->add($driveSearchFacetValue);
            }
        }
        if (count(array_unique(array_map('intval', $driveSpaceIds))) > 1) {
            $spacesQueryBuilder = $this->buildSpacesListQueryBuilder($driveSpaceIds, $driveNodeListQuery, $includeSystemOfSpaceIds);
            $spacesQueryBuilder->resetDQLPart('orderBy')
                ->select("{$alias}.driveSpaceId AS facetDriveSpaceId, COUNT({$alias}.id) AS facetCount")
                ->groupBy("{$alias}.driveSpaceId")
                ->orderBy('facetCount', 'DESC');
            $driveSearchFacets->spaces = new DriveSearchFacetValues();
            foreach ($spacesQueryBuilder->getQuery()->getArrayResult() as $spaceRow) {
                $driveSearchFacetValue = DriveSearchFacetValue::create((string)(int)$spaceRow['facetDriveSpaceId'], (int)$spaceRow['facetCount']);
                $driveSearchFacets->spaces->add($driveSearchFacetValue);
            }
        }
        return $driveSearchFacets;
    }

    /**
     * The condition "a file of this family" by the rules of {@see DriveFileFamily} (the same as its `findFamily()`):
     * the family's exact types; its prefixes without the exact types of every family and without a weak type whose
     * extension names a family; its extensions where the type is weak, tells nothing or names no family. A textual
     * family ({@see DriveFileFamily::TEXTUAL_FAMILIES}: TEXT, CODE) loses its types to a textual extension and takes
     * its extensions under any textual type (between TEXT and CODE the extension decides). OTHER: a file no other
     * family takes. Its parameters are named with `$parameterPrefix`, so several families fit one query.
     */
    public static function buildFamilyCondition(DoctrineQueryBuilder $queryBuilder, string $alias, string $family, string $parameterPrefix): string
    {
        DriveDqlFunctions::register($queryBuilder->getEntityManager()->getConfiguration());
        if ($family === DriveFileFamily::FAMILY_OTHER) {
            $queryBuilder->setParameter($parameterPrefix . 'NodeType', DriveNode::NODE_TYPE_FILE);
            $otherFamilyConditions = [];
            foreach (DriveFileFamily::FAMILIES as $familyIndex => $otherFamily) {
                if ($otherFamily !== DriveFileFamily::FAMILY_OTHER) {
                    $otherFamilyConditions[] = static::buildFamilyCondition($queryBuilder, $alias, $otherFamily, $parameterPrefix . 'Not' . $familyIndex);
                }
            }
            return "({$alias}.nodeType = :{$parameterPrefix}NodeType AND NOT (" . implode(' OR ', $otherFamilyConditions) . '))';
        }
        $contentTypeExpression = "COALESCE({$alias}.contentType, '')";
        $extensionExpression = "DRIVE_EXTENSION({$alias}.name)";
        $familyConditions = [];
        $isTextualFamily = in_array($family, DriveFileFamily::TEXTUAL_FAMILIES, true);
        $textualExtensions = DriveFileFamily::findTextualExtensions();
        // between the textual families the extension decides: a textual extension takes the file from the type's family
        $withoutTextualExtension = '';
        if ($isTextualFamily && $textualExtensions !== []) {
            $withoutTextualExtension = " AND {$extensionExpression} NOT IN (:{$parameterPrefix}TextualExtensions)";
            $queryBuilder->setParameter($parameterPrefix . 'TextualExtensions', $textualExtensions);
        }
        $exactContentTypes = DriveFileFamily::CONTENT_TYPES_BY_FAMILY[$family] ?? [];
        if ($exactContentTypes !== []) {
            $familyConditions[] = "({$contentTypeExpression} IN (:{$parameterPrefix}ContentTypes){$withoutTextualExtension})";
            $queryBuilder->setParameter($parameterPrefix . 'ContentTypes', $exactContentTypes);
        }
        // a weak type (text/plain) whose extension names a family belongs to that family, not to its prefix's
        $weakTypeWithFamilyExtension = "({$contentTypeExpression} IN (:{$parameterPrefix}WeakContentTypes) AND {$extensionExpression} IN (:{$parameterPrefix}AllExtensions))";
        $prefixConditions = [];
        foreach (array_values(DriveFileFamily::CONTENT_TYPE_PREFIXES_BY_FAMILY[$family] ?? []) as $prefixIndex => $contentTypePrefix) {
            $prefixConditions[] = "{$contentTypeExpression} LIKE :{$parameterPrefix}ContentTypePrefix{$prefixIndex}";
            $queryBuilder->setParameter($parameterPrefix . 'ContentTypePrefix' . $prefixIndex, addcslashes($contentTypePrefix, '%_\\') . '%');
        }
        if ($prefixConditions !== []) {
            $familyConditions[] = '((' . implode(' OR ', $prefixConditions) . ")"
                . " AND {$contentTypeExpression} NOT IN (:{$parameterPrefix}AllContentTypes) AND NOT {$weakTypeWithFamilyExtension}{$withoutTextualExtension})";
            $queryBuilder->setParameter($parameterPrefix . 'WeakContentTypes', DriveFileFamily::WEAK_CONTENT_TYPES)
                ->setParameter($parameterPrefix . 'AllExtensions', DriveFileFamily::findAllExtensions())
                ->setParameter($parameterPrefix . 'AllContentTypes', DriveFileFamily::findAllContentTypes());
        }
        $extensions = DriveFileFamily::EXTENSIONS_BY_FAMILY[$family] ?? [];
        if ($extensions !== []) {
            $anyPrefixConditions = [];
            foreach (DriveFileFamily::findAllContentTypePrefixes() as $prefixIndex => $contentTypePrefix) {
                $anyPrefixConditions[] = "{$contentTypeExpression} LIKE :{$parameterPrefix}AnyContentTypePrefix{$prefixIndex}";
                $queryBuilder->setParameter($parameterPrefix . 'AnyContentTypePrefix' . $prefixIndex, addcslashes($contentTypePrefix, '%_\\') . '%');
            }
            $familyConditions[] = "({$extensionExpression} IN (:{$parameterPrefix}Extensions) AND ({$contentTypeExpression} IN (:{$parameterPrefix}WeakContentTypes)"
                . " OR ({$contentTypeExpression} NOT IN (:{$parameterPrefix}AllContentTypes)" . ($anyPrefixConditions !== [] ? ' AND NOT (' . implode(' OR ', $anyPrefixConditions) . ')' : '') . ')))';
            $queryBuilder->setParameter($parameterPrefix . 'Extensions', $extensions)
                ->setParameter($parameterPrefix . 'WeakContentTypes', DriveFileFamily::WEAK_CONTENT_TYPES)
                ->setParameter($parameterPrefix . 'AllContentTypes', DriveFileFamily::findAllContentTypes());
        }
        if ($isTextualFamily && $extensions !== []) {
            // a textual type (an exact type of TEXT or CODE, or their prefix without another family's exact type)
            $textualTypeConditions = [];
            $textualContentTypes = DriveFileFamily::findTextualContentTypes();
            if ($textualContentTypes !== []) {
                $textualTypeConditions[] = "{$contentTypeExpression} IN (:{$parameterPrefix}TextualContentTypes)";
                $queryBuilder->setParameter($parameterPrefix . 'TextualContentTypes', $textualContentTypes);
            }
            $textualPrefixConditions = [];
            foreach (DriveFileFamily::findTextualContentTypePrefixes() as $prefixIndex => $contentTypePrefix) {
                $textualPrefixConditions[] = "{$contentTypeExpression} LIKE :{$parameterPrefix}TextualContentTypePrefix{$prefixIndex}";
                $queryBuilder->setParameter($parameterPrefix . 'TextualContentTypePrefix' . $prefixIndex, addcslashes($contentTypePrefix, '%_\\') . '%');
            }
            if ($textualPrefixConditions !== []) {
                $textualTypeConditions[] = '((' . implode(' OR ', $textualPrefixConditions) . ") AND {$contentTypeExpression} NOT IN (:{$parameterPrefix}AllContentTypes))";
                $queryBuilder->setParameter($parameterPrefix . 'AllContentTypes', DriveFileFamily::findAllContentTypes());
            }
            if ($textualTypeConditions !== []) {
                $familyConditions[] = "({$extensionExpression} IN (:{$parameterPrefix}Extensions) AND (" . implode(' OR ', $textualTypeConditions) . '))';
            }
        }
        if ($familyConditions === []) {
            return "{$alias}.id IS NULL";
        }
        $queryBuilder->setParameter($parameterPrefix . 'NodeType', DriveNode::NODE_TYPE_FILE);
        return "({$alias}.nodeType = :{$parameterPrefix}NodeType AND (" . implode(' OR ', $familyConditions) . '))';
    }

    /**
     * Files whose node origin is one of `$origins` (none: no filter); the node's origin is set by its first write and
     * never changes. `$keepsFolders`: a folder listing keeps its folders (to go deeper), a recursive list is a flat
     * file list. A node without a stored origin matches none.
     *
     * @param string[] $origins
     */
    public static function applyOriginsFilter(DoctrineQueryBuilder $queryBuilder, string $alias, array $origins, bool $keepsFolders): void
    {
        if ($origins === []) {
            return;
        }
        $originCondition = "({$alias}.nodeType = :originFileNodeType AND {$alias}.origin IN (:listOrigins))";
        $queryBuilder->setParameter('originFileNodeType', DriveNode::NODE_TYPE_FILE)
            ->setParameter('listOrigins', array_values(array_unique($origins)));
        if ($keepsFolders) {
            $originCondition = "({$alias}.nodeType = :originFolderNodeType OR {$originCondition})";
            $queryBuilder->setParameter('originFolderNodeType', DriveNode::NODE_TYPE_FOLDER);
        }
        $queryBuilder->andWhere($originCondition);
    }

    /**
     * Files of any of the families (none: no filter), as one OR condition.
     *
     * @param string[] $families
     */
    public static function applyFamiliesFilter(DoctrineQueryBuilder $queryBuilder, string $alias, array $families): void
    {
        if ($families === []) {
            return;
        }
        $familyConditions = [];
        foreach (array_values(array_unique($families)) as $familyIndex => $family) {
            $familyConditions[] = static::buildFamilyCondition($queryBuilder, $alias, $family, 'family' . $familyIndex);
        }
        $queryBuilder->andWhere('(' . implode(' OR ', $familyConditions) . ')');
    }

    /**
     * The change window, the size range (files only) and the folder of a list query; `$belowFolderNodeIds` is the
     * folder and every folder below it ({@see findFolderSubtreeIds()}).
     *
     * @param int[] $belowFolderNodeIds
     * @throws BadRequestException
     */
    public static function applySearchFilters(DoctrineQueryBuilder $queryBuilder, string $alias, DriveNodeListQuery $driveNodeListQuery, array $belowFolderNodeIds = []): void
    {
        if ($driveNodeListQuery->modifiedFrom !== null) {
            $queryBuilder->andWhere("COALESCE({$alias}.updated, {$alias}.created) >= :modifiedFrom")->setParameter('modifiedFrom', $driveNodeListQuery->buildStoredStartOfDay($driveNodeListQuery->modifiedFrom));
        }
        if ($driveNodeListQuery->modifiedTo !== null) {
            $queryBuilder->andWhere("COALESCE({$alias}.updated, {$alias}.created) <= :modifiedTo")->setParameter('modifiedTo', $driveNodeListQuery->buildStoredEndOfDay($driveNodeListQuery->modifiedTo));
        }
        if ($driveNodeListQuery->minSizeBytes !== null || $driveNodeListQuery->maxSizeBytes !== null) {
            if (($driveNodeListQuery->minSizeBytes ?? 0) < 0 || ($driveNodeListQuery->maxSizeBytes ?? 0) < 0) {
                throw new BadRequestException('A size is zero or more bytes.');
            }
            $queryBuilder->andWhere("{$alias}.nodeType = :sizeNodeType")->setParameter('sizeNodeType', DriveNode::NODE_TYPE_FILE);
            if ($driveNodeListQuery->minSizeBytes !== null) {
                $queryBuilder->andWhere("{$alias}.sizeBytes >= :minSizeBytes")->setParameter('minSizeBytes', $driveNodeListQuery->minSizeBytes);
            }
            if ($driveNodeListQuery->maxSizeBytes !== null) {
                $queryBuilder->andWhere("{$alias}.sizeBytes <= :maxSizeBytes")->setParameter('maxSizeBytes', $driveNodeListQuery->maxSizeBytes);
            }
        }
        if ($driveNodeListQuery->belowFolderNodeId !== null) {
            $queryBuilder->andWhere("{$alias}.parentNodeId IN (:belowFolderNodeIds)")
                ->setParameter('belowFolderNodeIds', $belowFolderNodeIds);
        }
        if ($driveNodeListQuery->unreadableKinds !== []) {
            static::applyUnreadableFilter($queryBuilder, $alias, $driveNodeListQuery->unreadableKinds);
        }
        // tags are stored as `,tag1,tag2,` (lower case): each named tag must be among them
        foreach (array_values($driveNodeListQuery->tags) as $tagIndex => $tag) {
            $queryBuilder->andWhere("{$alias}.tags LIKE :tagPattern{$tagIndex}")
                ->setParameter('tagPattern' . $tagIndex, '%,' . addcslashes(mb_strtolower(trim($tag)), '%_\\') . ',%');
        }
    }

    /**
     * Only the files whose content the index cannot read, of the given kinds (one OR condition): SCANNED_PDF, a PDF of
     * the current version whose text job found no text layer and OCR did not read (`TEXT_STATE` derivative with
     * `NO_TEXT_LAYER`); PICTURE_WITHOUT_DESCRIPTION, a picture (a type the previews take) without description, tags
     * or ready machine caption. Released versions only. Without the derivatives table (a schema before previews) no
     * file is known as unreadable: the condition matches nothing.
     *
     * @param string[] $unreadableKinds {@see DriveNodeListQuery::UNREADABLE_KINDS}
     */
    public static function applyUnreadableFilter(DoctrineQueryBuilder $queryBuilder, string $alias, array $unreadableKinds): void
    {
        $unreadableConditions = [];
        $isDerivativesTablePresent = false;
        try {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            $isDerivativesTablePresent = $driveBlobDerivativesService->isDerivativesTablePresent();
        } catch (Throwable) {
        }
        if ($isDerivativesTablePresent) {
            $versionModel = DBDriveFileVersionModel::class;
            $blobModel = DBDriveBlobModel::class;
            $derivativeModel = DBDriveBlobDerivativeModel::class;
            $queryBuilder->setParameter('unreadableNodeType', DriveNode::NODE_TYPE_FILE)
                ->setParameter('unreadableReleased', DriveBlob::STATE_RELEASED);
            if (in_array(DriveNodeListQuery::UNREADABLE_SCANNED_PDF, $unreadableKinds, true)) {
                $unreadableConditions[] = "EXISTS (SELECT 1 FROM {$versionModel} unreadablePdfVersion, {$blobModel} unreadablePdfBlob, {$derivativeModel} unreadableTextState"
                    . " WHERE unreadablePdfVersion.id = {$alias}.currentVersionId AND unreadablePdfBlob.id = unreadablePdfVersion.driveBlobId AND unreadablePdfBlob.state = :unreadableReleased"
                    . ' AND unreadableTextState.driveBlobId = unreadablePdfBlob.id AND unreadableTextState.kind = :unreadableTextStateKind'
                    . ' AND unreadableTextState.variant = :unreadableTextStateVariant AND unreadableTextState.failureReasonCode = :unreadableNoTextLayer)';
                $queryBuilder->setParameter('unreadableTextStateKind', DriveBlobDerivative::KIND_TEXT_STATE)
                    ->setParameter('unreadableTextStateVariant', DriveBlobDerivative::VARIANT_TEXT_STATE)
                    ->setParameter('unreadableNoTextLayer', DriveDocumentText::REASON_NO_TEXT_LAYER);
            }
            if (in_array(DriveNodeListQuery::UNREADABLE_PICTURE_WITHOUT_DESCRIPTION, $unreadableKinds, true)) {
                $unreadableConditions[] = "(({$alias}.description IS NULL OR TRIM({$alias}.description) = '') AND ({$alias}.tags IS NULL OR TRIM({$alias}.tags) = '' OR {$alias}.tags = ',')"
                    . " AND EXISTS (SELECT 1 FROM {$versionModel} unreadablePictureVersion, {$blobModel} unreadablePictureBlob"
                    . " WHERE unreadablePictureVersion.id = {$alias}.currentVersionId AND unreadablePictureBlob.id = unreadablePictureVersion.driveBlobId"
                    . ' AND unreadablePictureBlob.state = :unreadableReleased AND LOWER(unreadablePictureBlob.contentType) IN (:unreadablePictureTypes))'
                    . " AND NOT EXISTS (SELECT 1 FROM {$versionModel} captionVersion, {$derivativeModel} unreadableCaption"
                    . " WHERE captionVersion.id = {$alias}.currentVersionId AND unreadableCaption.driveBlobId = captionVersion.driveBlobId"
                    . ' AND unreadableCaption.kind = :unreadableCaptionKind AND unreadableCaption.variant = :unreadableCaptionVariant AND unreadableCaption.state = :unreadableCaptionReady))';
                $queryBuilder->setParameter('unreadablePictureTypes', DriveBlobDerivativesService::PICTURE_SOURCE_CONTENT_TYPES)
                    ->setParameter('unreadableCaptionKind', DriveBlobDerivative::KIND_CAPTION)
                    ->setParameter('unreadableCaptionVariant', DriveBlobDerivative::VARIANT_CAPTION)
                    ->setParameter('unreadableCaptionReady', DriveBlobDerivative::STATE_READY);
            }
        }
        $queryBuilder->andWhere($unreadableConditions !== []
            ? "{$alias}.nodeType = :unreadableNodeType AND (" . implode(' OR ', $unreadableConditions) . ')'
            : "{$alias}.id IS NULL");
    }

    /**
     * The folder names of search hits ({@see DriveNodeListItem::$folderNames}): from below each hit's space root down
     * to the folder that holds it, read for the whole page in one recursive query over the parents (at most
     * {@see MAX_PATH_DEPTH} levels). A hit whose chain cannot be read keeps an empty list.
     */
    public function applyFolderNamesToListItems(DriveNodeListItems $driveNodeListItems): void
    {
        $parentNodeIds = [];
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            if (property_exists($driveNodeListItem, 'folderNames') && $driveNodeListItem->parentNodeId !== null) {
                $parentNodeIds[(int)$driveNodeListItem->parentNodeId] = true;
            }
        }
        if ($parentNodeIds === []) {
            return;
        }
        $nodesTable = DBDriveNodeModel::getTableName();
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE "chain" AS ('
            . ' SELECT "node"."id" AS "startId", "node"."id", "node"."parentNodeId", "node"."name", 0 AS "depth" FROM "' . $nodesTable . '" AS "node" WHERE "node"."id" = ANY(CAST(? AS bigint[]))'
            . ' UNION ALL SELECT "chain"."startId", "parent"."id", "parent"."parentNodeId", "parent"."name", "chain"."depth" + 1 FROM "' . $nodesTable . '" AS "parent"'
            . ' JOIN "chain" ON "parent"."id" = "chain"."parentNodeId" WHERE "chain"."depth" < ?)'
            . ' SELECT "startId", "name", "depth" FROM "chain" WHERE "parentNodeId" IS NOT NULL ORDER BY "startId", "depth" DESC',
            ['{' . implode(',', array_keys($parentNodeIds)) . '}', self::MAX_PATH_DEPTH]
        );
        $folderNamesByParentId = [];
        foreach ($rows as $row) {
            $folderNamesByParentId[(int)$row['startId']][] = (string)$row['name'];
        }
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            if (property_exists($driveNodeListItem, 'folderNames') && $driveNodeListItem->parentNodeId !== null) {
                $driveNodeListItem->folderNames = $folderNamesByParentId[(int)$driveNodeListItem->parentNodeId] ?? [];
            }
        }
    }

    /**
     * {@see findFolderSubtreeIds()} of a space given by its id (the caller checked the read right on it)
     *
     * @return int[]
     * @throws NotFoundException
     */
    public function findFolderSubtreeIdsOfSpaceId(int $driveSpaceId, int $folderNodeId): array
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        return $this->findFolderSubtreeIds($driveSpace, $folderNodeId);
    }

    /**
     * The ids of a folder and of every live folder below it, read from the space's folder tree in one query.
     *
     * @return int[]
     * @throws NotFoundException
     */
    public function findFolderSubtreeIds(DriveSpace $driveSpace, int $folderNodeId): array
    {
        $folderNode = $this->findNodeOfSpace($driveSpace, $folderNodeId);
        if ($folderNode === null || !$folderNode->isFolder()) {
            throw new NotFoundException('Folder not found.');
        }
        $childIdsByParentId = [];
        foreach ($this->findFoldersOfSpace($driveSpace, self::MAX_FOLDER_TREE_SIZE, true)->getElements() as $folder) {
            if ($folder->parentNodeId !== null) {
                $childIdsByParentId[(int)$folder->parentNodeId][] = (int)$folder->id;
            }
        }
        return static::collectSubtreeIds((int)$folderNode->id, $childIdsByParentId);
    }

    /**
     * A folder and every folder below it, breadth first.
     *
     * @param array<int, int[]> $childIdsByParentId
     * @return int[]
     */
    public static function collectSubtreeIds(int $folderNodeId, array $childIdsByParentId): array
    {
        $subtreeIds = [$folderNodeId];
        for ($index = 0; $index < count($subtreeIds); $index++) {
            foreach ($childIdsByParentId[$subtreeIds[$index]] ?? [] as $childId) {
                if (!in_array($childId, $subtreeIds, true)) {
                    $subtreeIds[] = $childId;
                }
            }
        }
        return $subtreeIds;
    }

    /** Orders folders before files and links (a node type's name would sort FILE before FOLDER) */
    protected function applyFoldersFirstOrder(DoctrineQueryBuilder $queryBuilder, string $alias): void
    {
        $queryBuilder->addSelect($this->buildFolderRankExpression($alias) . ' AS HIDDEN folderRank')
            ->setParameter('folderNodeType', DriveNode::NODE_TYPE_FOLDER)
            ->addOrderBy('folderRank', 'ASC');
    }

    /** 0 for a folder, 1 for a file or a link */
    protected function buildFolderRankExpression(string $alias): string
    {
        return "(CASE WHEN {$alias}.nodeType = :folderNodeType THEN 0 ELSE 1 END)";
    }

    /** The cursor of an offset-paged list (a filtered or reordered one): `o:<offset>` */
    public static function buildOffsetCursor(int $offset): string
    {
        return self::OFFSET_CURSOR_PREFIX . $offset;
    }

    /** The offset of an `o:<offset>` cursor; null for any other cursor */
    public static function parseOffsetCursor(?string $cursor): ?int
    {
        if ($cursor === null || !str_starts_with($cursor, self::OFFSET_CURSOR_PREFIX)) {
            return null;
        }
        $offset = substr($cursor, strlen(self::OFFSET_CURSOR_PREFIX));
        return ctype_digit($offset) ? (int)$offset : null;
    }

    /**
     * The creators of the live nodes of a space (no folder), of a folder's children, or with `$isRecursive` of a folder
     * and everything below it (C18): principal keys with their node and file counts, most nodes first, then by key; at
     * most {@see MAX_UPLOADERS} (one more is read to tell a cut answer). Nodes without a creator are left out. One
     * grouped query on (`driveSpaceId`, `createdByPrincipalKey`).
     *
     * @throws NotFoundException
     */
    public function findUploaders(DriveSpace $driveSpace, ?int $folderNodeId = null, bool $isRecursive = false, bool $includeSystem = false): DriveUploaders
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("{$alias}.createdByPrincipalKey AS principalKey")
            ->addSelect("COUNT({$alias}.id) AS nodeCount")
            ->addSelect("SUM(CASE WHEN {$alias}.nodeType = :uploaderFileNodeType THEN 1 ELSE 0 END) AS fileCount")
            ->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->andWhere("{$alias}.parentNodeId IS NOT NULL")
            ->andWhere("{$alias}.createdByPrincipalKey IS NOT NULL")
            ->setParameter('uploaderFileNodeType', DriveNode::NODE_TYPE_FILE)
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->groupBy("{$alias}.createdByPrincipalKey")
            ->orderBy('nodeCount', 'DESC')
            ->addOrderBy("{$alias}.createdByPrincipalKey", 'ASC')
            ->setMaxResults(self::MAX_UPLOADERS + 1);
        if ($folderNodeId !== null) {
            $folderNode = $this->findNodeOfSpace($driveSpace, $folderNodeId);
            if ($folderNode === null || !$folderNode->isFolder()) {
                throw new NotFoundException('Folder not found.');
            }
            $queryBuilder->andWhere("{$alias}.parentNodeId IN (:uploaderParentNodeIds)")
                ->setParameter('uploaderParentNodeIds', $isRecursive ? $this->findFolderSubtreeIds($driveSpace, $folderNodeId) : [(int)$folderNode->id]);
        }
        if (!$includeSystem) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        }
        $driveUploaders = new DriveUploaders();
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            $driveUploader = DriveUploader::create((string)$row['principalKey'], (int)$row['nodeCount'], (int)$row['fileCount']);
            $driveUploaders->add($driveUploader);
        }
        return $driveUploaders;
    }

    /**
     * About how many entries an unfiltered list has, from counters: a folder's live children, or every live file and
     * folder of the space for a recursive list. Null for a filtered list (a count would cost a query per page).
     */
    public function findApproximateTotalCount(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery): ?int
    {
        if (!$driveNodeListQuery->isUnfiltered()) {
            return null;
        }
        if ($driveNodeListQuery->isRecursive) {
            // a folder's subtree keeps no counter
            return $driveNodeListQuery->folderNodeId === null ? (int)$driveSpace->fileCount + max(0, (int)$driveSpace->folderCount) : null;
        }
        $folderNode = $driveNodeListQuery->folderNodeId !== null
            ? $this->findNodeOfSpace($driveSpace, $driveNodeListQuery->folderNodeId)
            : $this->findRootNode($driveSpace);
        return $folderNode !== null && $folderNode->isFolder() ? (int)$folderNode->childCount : null;
    }

    /**
     * One page of a space's trash: the nodes trashed on their own (what a folder took along is restored and purged
     * with it), most recently trashed first.
     */
    public function findTrashedNodes(DriveSpace $driveSpace, int $offset = 0, int $limit = 100): DriveNodes
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.trashedAt IS NOT NULL")
            ->andWhere("{$alias}.trashedWithNodeId IS NULL")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->orderBy("{$alias}.trashedAt", 'DESC')
            ->addOrderBy("{$alias}.id", 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(self::MAX_LIST_LIMIT, $limit)));
        $driveNodes = $repoClass->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /**
     * Every live folder of a space (the root included), flat, by name: a folder tree in one call. At most `$limit`
     * (one more is read to tell a cut list).
     */
    public function findFoldersOfSpace(DriveSpace $driveSpace, int $limit = self::MAX_FOLDER_TREE_SIZE, bool $includeSystem = false): DriveNodes
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.nodeType = :nodeType")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->setParameter('nodeType', DriveNode::NODE_TYPE_FOLDER)
            ->orderBy("{$alias}.nameSlot", 'ASC')
            ->setMaxResults(max(1, min(self::MAX_FOLDER_TREE_SIZE, $limit)) + 1);
        if (!$includeSystem) {
            $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
        }
        $driveNodes = $repoClass->find($queryBuilder, false);
        return $driveNodes instanceof DriveNodes ? $driveNodes : new DriveNodes();
    }

    /**
     * The list entries of nodes for a file manager: family, scan status of what each file shows, a pending newer
     * version, uncommitted working-copy changes, people's display names, thumbnails of released raster images and,
     * for trashed nodes, the purge date. A handful of batch queries for the whole page.
     */
    public function buildListItems(DriveNodes $driveNodes, DriveSpace $driveSpace): DriveNodeListItems
    {
        $versionIds = [];
        $nodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            $nodeIds[] = (int)$driveNode->id;
            foreach ([$driveNode->currentVersionId, $driveNode->latestVersionId] as $versionId) {
                if ($versionId !== null) {
                    $versionIds[] = (int)$versionId;
                }
            }
        }
        $driveFileVersionsById = [];
        foreach ($this->getDriveVersionsService()->findVersionsByIds($versionIds)->getElements() as $driveFileVersion) {
            $driveFileVersionsById[(int)$driveFileVersion->id] = $driveFileVersion;
        }
        $blobIds = [];
        foreach ($driveFileVersionsById as $driveFileVersion) {
            $blobIds[] = (int)$driveFileVersion->driveBlobId;
        }
        $driveBlobsById = [];
        foreach ($this->getDriveBlobsService()->findBlobsByIds($blobIds)->getElements() as $driveBlob) {
            $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
        }
        $nodeIdsWithStagedChanges = array_flip($this->getDriveWorkingCopiesService()->findNodeIdsWithStagedChanges((int)$driveSpace->id, $nodeIds));
        $creationOnBehalfOfPrincipalKeys = $this->getDriveChangesService()->findCreationOnBehalfOfPrincipalKeys($nodeIds);
        /** @var DriveCopyOriginsService $driveCopyOriginsService */
        $driveCopyOriginsService = DDDService::instance()->getService(DriveCopyOriginsService::class);
        // the chip of a list marks the files created as a copy (node origin IMPORT): one query for those only
        $copiedNodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            if (($driveNode->origin ?? null) === DriveNode::ORIGIN_IMPORT && $driveNode->isFile()) {
                $copiedNodeIds[] = (int)$driveNode->id;
            }
        }
        $driveFileCopyOrigins = $driveCopyOriginsService->findSnapshotOriginsOfNodes($copiedNodeIds);
        $audience = $this->getDriveSpacesService()->getCurrentAudience();
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        $driveOfficeRenditionsService = $this->getDriveOfficeRenditionsService();
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        // the previews of the shown pictures and PDFs: one query for the list (nothing without the derivatives table)
        $pictureBlobIds = [];
        foreach ($driveBlobsById as $driveBlob) {
            if ($driveBlob->state === DriveBlob::STATE_RELEASED && $driveBlobDerivativesService->isDerivativeSourceBlob($driveBlob)) {
                $pictureBlobIds[] = (int)$driveBlob->id;
            }
        }
        $isPreviewAvailable = $pictureBlobIds !== [] && $driveBlobDerivativesService->isAvailable();
        $driveBlobDerivatives = $isPreviewAvailable ? $driveBlobDerivativesService->findDerivativesOfBlobIds($pictureBlobIds) : new DriveBlobDerivatives();
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($driveNodes->getElements() as $driveNode) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->id = (int)$driveNode->id;
            $driveNodeListItem->driveSpaceId = (int)$driveNode->driveSpaceId;
            $driveNodeListItem->parentNodeId = $driveNode->parentNodeId;
            $driveNodeListItem->nodeType = (string)$driveNode->nodeType;
            $driveNodeListItem->name = (string)$driveNode->name;
            $driveNodeListItem->description = $driveNode->description;
            $driveNodeListItem->tags = $driveNode->getTagList();
            $driveNodeListItem->isContentUntrusted = (bool)$driveNode->isContentUntrusted;
            $driveNodeListItem->isSystem = (bool)$driveNode->isSystem;
            $driveNodeListItem->hasWorkingCopyChanges = isset($nodeIdsWithStagedChanges[(int)$driveNode->id]);
            // principal keys only: the client fills the names (docs/api.md 3.1)
            $driveNodeListItem->createdByPrincipalKey = $driveNode->createdByPrincipalKey ?? null;
            $driveNodeListItem->createdOnBehalfOfPrincipalKey = $creationOnBehalfOfPrincipalKeys[(int)$driveNode->id] ?? null;
            $driveNodeListItem->createdAt = $driveNode->getCreatedTime();
            $driveNodeListItem->updatedAt = $driveNode->getLastEditTime();
            $driveNodeListItem->trashedAt = $driveNode->trashedAt;
            $driveNodeListItem->trashedByPrincipalKey = $driveNode->trashedByPrincipalKey ?? null;
            $driveNodeListItem->purgeAfter = $driveNode->trashedAt !== null
                ? DateTime::fromTimestamp($driveNode->trashedAt->getTimestamp() + $driveSpace->getTrashRetentionDays() * 86400) : null;
            if ($driveNode->isFolder()) {
                $driveNodeListItem->childCount = (int)$driveNode->childCount;
                $driveNodeListItems->add($driveNodeListItem);
                continue;
            }
            $driveFileCopyOrigin = $driveFileCopyOrigins->findByDriveNodeId((int)$driveNode->id);
            $driveNodeListItem->copySourceName = $driveFileCopyOrigin?->sourceName;
            $driveNodeListItem->copyProvider = $driveFileCopyOrigin?->provider;
            $driveNodeListItem->extension = DriveFileFamily::findExtension((string)$driveNode->name);
            $driveNodeListItem->family = DriveFileFamily::findFamily($driveNode->contentType, (string)$driveNode->name);
            $driveNodeListItem->contentType = $driveNode->contentType;
            $driveNodeListItem->sizeBytes = $driveNode->sizeBytes;
            $driveNodeListItem->aiImageKind = $driveNode->aiImageKind ?? null;
            $driveNodeListItem->versionNumber = $driveNode->versionNumber;
            $shownVersion = $driveFileVersionsById[(int)($driveNode->currentVersionId ?? $driveNode->latestVersionId)] ?? null;
            $shownBlob = $shownVersion !== null ? ($driveBlobsById[(int)$shownVersion->driveBlobId] ?? null) : null;
            // the file's origin (first write) and the shown version's; a connected drive's space carries neither
            if ($driveNode->isFile() && !$driveSpace->isExternal()) {
                $driveNodeListItem->origin = $driveNode->origin ?? null;
                $driveNodeListItem->currentVersionOrigin = $shownVersion?->origin;
            }
            $driveNodeListItem->scanStatus = $shownBlob?->findScanStatus();
            $latestVersion = $driveFileVersionsById[(int)$driveNode->latestVersionId] ?? null;
            $latestBlob = $latestVersion !== null ? ($driveBlobsById[(int)$latestVersion->driveBlobId] ?? null) : null;
            $driveNodeListItem->hasPendingVersion = $driveNode->currentVersionId !== null
                && $driveNode->latestVersionId !== null
                && (int)$driveNode->latestVersionId !== (int)$driveNode->currentVersionId
                && $latestBlob !== null
                && in_array($latestBlob->findScanStatus(), [DriveBlob::SCAN_STATUS_UPLOADING, DriveBlob::SCAN_STATUS_PENDING], true);
            if ($driveNode->currentVersionId !== null && $latestVersion !== null && $latestBlob !== null
                && (int)$driveNode->latestVersionId !== (int)$driveNode->currentVersionId
            ) {
                $driveNodeListItem->latestVersionNumber = $latestVersion->versionNumber;
                $driveNodeListItem->latestVersionScanStatus = $latestBlob->findScanStatus();
                $driveNodeListItem->latestVersionStateReason = $latestBlob->isReadableByPeople() ? null : $latestBlob->stateReason;
                // the code a screen reads (SCAN_TOO_LARGE: locked above the scan limit, with that limit); set only where
                // the list item of the installed ddd-clouddrive carries them (older releases do not)
                if (property_exists($driveNodeListItem, 'latestVersionStateReasonCode')) {
                    $driveNodeListItem->latestVersionStateReasonCode = $latestBlob->isReadableByPeople() ? null : DriveProviderMalwareScansService::findStateReasonCodeForCaller($latestBlob);
                }
                if (property_exists($driveNodeListItem, 'latestVersionScanLimitBytes')) {
                    $driveNodeListItem->latestVersionScanLimitBytes = $latestBlob->isReadableByPeople() ? null : $latestBlob->scanLimitBytes;
                }
            }
            // no URL in a service answer (docs/api.md 3.1): the client mints the thumbnail URL of a released raster image
            $driveNodeListItem->hasPdfRendition = $shownBlob !== null && $shownBlob->isReadableByPeople()
                && $driveOfficeRenditionsService->isRenditionOffered($driveNode, (int)$shownBlob->sizeBytes, $shownBlob->contentType)
                && $driveContentGrantsService->isVariantAllowed($driveNode, DriveContentGrant::PURPOSE_RENDITION, $audience);
            if ($isPreviewAvailable && $shownVersion !== null && $shownBlob !== null && $shownBlob->state === DriveBlob::STATE_RELEASED
                && (int)$driveNode->currentVersionId === (int)$shownVersion->id && in_array((int)$shownBlob->id, $pictureBlobIds, true)
            ) {
                static::applyPreviewToListItem($driveNodeListItem, $driveBlobDerivatives, (int)$shownBlob->id, (int)$shownVersion->id);
            }
            $driveNodeListItem->hasSanitizedImage = $shownBlob !== null && $shownBlob->isReadableByPeople()
                && $driveContentGrantsService->isSanitizedImageOffered($shownBlob->contentType, (int)$shownBlob->sizeBytes)
                && $driveContentGrantsService->isVariantAllowed($driveNode, DriveContentGrant::PURPOSE_INLINE, $audience);
            $driveNodeListItems->add($driveNodeListItem);
        }
        return $driveNodeListItems;
    }

    /**
     * The preview fields of a released picture's (PDF's, Office document's) list item from its blob's derivatives: the
     * THUMBNAIL's state (PENDING while its rows are not made yet), the READY kinds, the version they belong to, the
     * placeholder and the size of the largest READY one; a text file's EXCERPT instead: its state and its text.
     */
    public static function applyPreviewToListItem(DriveNodeListItem $driveNodeListItem, DriveBlobDerivatives $driveBlobDerivatives, int $driveBlobId, int $driveFileVersionId): void
    {
        $excerptDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, DriveBlobDerivative::KIND_EXCERPT);
        if ($excerptDerivative !== null) {
            // a text file: its first lines instead of a picture
            $driveNodeListItem->previewState = $excerptDerivative->state;
            $driveNodeListItem->previewVersionId = $driveFileVersionId;
            $driveNodeListItem->previewExcerpt = $excerptDerivative->isExcerptReady() ? $excerptDerivative->placeholder : null;
            $driveNodeListItem->previewKinds = [];
            return;
        }
        $thumbnailDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, DriveBlobDerivative::KIND_THUMBNAIL);
        $driveNodeListItem->previewState = $thumbnailDerivative?->state ?? DriveBlobDerivative::STATE_PENDING;
        $driveNodeListItem->previewVersionId = $driveFileVersionId;
        $driveNodeListItem->previewPlaceholder = $thumbnailDerivative?->placeholder;
        $previewKinds = [];
        foreach (DriveBlobDerivative::PICTURE_KINDS as $kind) {
            $driveBlobDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, $kind);
            if ($driveBlobDerivative === null || !$driveBlobDerivative->isReady()) {
                continue;
            }
            $previewKinds[] = $kind;
            $driveNodeListItem->previewWidth = $driveBlobDerivative->width;
            $driveNodeListItem->previewHeight = $driveBlobDerivative->height;
        }
        $driveNodeListItem->previewKinds = $previewKinds;
    }

    /**
     * Moves up to {@see DriveNodeBulkResult::MAX_NODES} nodes of one space into a folder of it, in one transaction.
     * A node that cannot move (a name taken there, a folder into itself, the root) is skipped with its reason.
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function moveNodes(DriveSpace $driveSpace, array $driveNodeIds, DriveNode $targetFolderNode): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_WRITE);
        if (!$targetFolderNode->isFolder() || $targetFolderNode->isTrashed() || (int)$targetFolderNode->driveSpaceId !== (int)$driveSpace->id) {
            throw new BadRequestException('The target is no live folder of this space.');
        }
        return $this->applyBulkAction($driveSpace, $driveNodeIds, self::BULK_ACTION_MOVE, $targetFolderNode);
    }

    /**
     * Trashes up to {@see DriveNodeBulkResult::MAX_NODES} nodes of one space in one transaction (folders with their
     * subtree).
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function trashNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_WRITE);
        return $this->applyBulkAction($driveSpace, $driveNodeIds, self::BULK_ACTION_TRASH);
    }

    /**
     * Restores up to {@see DriveNodeBulkResult::MAX_NODES} trashed nodes of one space in one transaction.
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function restoreNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_WRITE);
        return $this->applyBulkAction($driveSpace, $driveNodeIds, self::BULK_ACTION_RESTORE);
    }

    /**
     * The nodes of a bulk request: distinct, at most {@see DriveNodeBulkResult::MAX_NODES}, all of the space.
     *
     * @param int[] $driveNodeIds
     * @return int[]
     * @throws BadRequestException
     */
    public static function normalizeBulkNodeIds(array $driveNodeIds): array
    {
        $normalizedNodeIds = [];
        foreach ($driveNodeIds as $driveNodeId) {
            if ((int)$driveNodeId > 0) {
                $normalizedNodeIds[(int)$driveNodeId] = (int)$driveNodeId;
            }
        }
        $normalizedNodeIds = array_values($normalizedNodeIds);
        if ($normalizedNodeIds === []) {
            throw new BadRequestException('No nodes given.');
        }
        if (count($normalizedNodeIds) > DriveNodeBulkResult::MAX_NODES) {
            throw new BadRequestException(sprintf('At most %d nodes per request (%d given).', DriveNodeBulkResult::MAX_NODES, count($normalizedNodeIds)));
        }
        return $normalizedNodeIds;
    }

    /**
     * Applies one action to the nodes in one transaction: a node of another space, or one the action refuses, is
     * skipped with its reason; any other failure rolls everything back.
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    protected function applyBulkAction(DriveSpace $driveSpace, array $driveNodeIds, string $bulkAction, ?DriveNode $targetFolderNode = null): DriveNodeBulkResult
    {
        $driveNodeIds = static::normalizeBulkNodeIds($driveNodeIds);
        $driveNodeBulkResult = new DriveNodeBulkResult();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        // a bulk restore locks in the order of a single restore and a move, over all its nodes: every node row first,
        // then the blobs to scan of all of them in one pass in the order of their ids, then the counters and changes
        $restoredNodesById = [];
        $restoredCountsByNodeId = [];
        $nodeIdsToScanAfterRestore = [];
        $connection->beginTransaction();
        try {
            foreach ($driveNodeIds as $driveNodeId) {
                $driveNode = $this->findNodeOfSpace($driveSpace, $driveNodeId);
                if ($driveNode === null) {
                    DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, $driveNodeId, DriveNodeBulkSkipWithCode::REASON_NOT_FOUND, 'not found in this space');
                    continue;
                }
                try {
                    if ($bulkAction === self::BULK_ACTION_RESTORE) {
                        $restoredCounts = new DriveNodeCounts();
                        array_push($nodeIdsToScanAfterRestore, ...$this->writeRestoredNodeRowsOfBulk($driveNode, $restoredCounts, $driveNodeBulkResult));
                        $restoredNodesById[$driveNodeId] = $driveNode;
                        $restoredCountsByNodeId[$driveNodeId] = $restoredCounts;
                    } else {
                        $this->applyBulkActionToNode($driveNode, $bulkAction, $targetFolderNode, $driveNodeBulkResult);
                    }
                } catch (BadRequestException|DriveServiceConflictException $refusal) {
                    // a refused node (a taken name, a node held by a transfer) is skipped with its reason and code
                    DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, $driveNodeId, static::findBulkReasonCode($refusal), $refusal->getMessage());
                }
            }
            $this->requeueUnscannedBlobsOfNodes(array_values(array_unique($nodeIdsToScanAfterRestore)));
            foreach ($restoredNodesById as $driveNodeId => $restoredNode) {
                $this->writeCountersAndChangeOfRestoredNode($restoredNode, $restoredCountsByNodeId[$driveNodeId], null);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        return $driveNodeBulkResult;
    }

    /** The `reasonCode` of a node a bulk action refused ({@see DriveNodeBulkSkipWithCode}) */
    public static function findBulkReasonCode(BadRequestException|DriveServiceConflictException $refusal): string
    {
        if ($refusal instanceof DriveServiceConflictException) {
            return $refusal->reasonCode === DriveReasonCodes::NODE_LOCKED_BY_TRANSFER ? DriveNodeBulkSkipWithCode::REASON_LOCKED : DriveNodeBulkSkipWithCode::REASON_INVALID;
        }
        $reasonCode = $refusal instanceof DriveServiceBadRequestException ? $refusal->reasonCode : null;
        return $reasonCode !== null && defined(DriveNodeBulkSkipWithCode::class . '::REASON_' . $reasonCode) ? $reasonCode : DriveNodeBulkSkipWithCode::REASON_INVALID;
    }

    /**
     * @throws BadRequestException
     */
    protected function applyBulkActionToNode(DriveNode $driveNode, string $bulkAction, ?DriveNode $targetFolderNode, DriveNodeBulkResult $driveNodeBulkResult): void
    {
        $isFolder = $driveNode->isFolder();
        if ($bulkAction === self::BULK_ACTION_MOVE) {
            if ($driveNode->isTrashed()) {
                throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_TRASHED, 'in the trash');
            }
            $this->moveNode($driveNode, $targetFolderNode, null);
        } elseif ($bulkAction === self::BULK_ACTION_TRASH) {
            if ($driveNode->isTrashed()) {
                throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_TRASHED, 'already in the trash');
            }
            $this->trashNode($driveNode);
        } else {
            static::requireRestorableInBulk($driveNode);
            $this->restoreNode($driveNode);
        }
        $driveNodeBulkResult->processedCount++;
        $isFolder ? $driveNodeBulkResult->folderCount++ : $driveNodeBulkResult->fileCount++;
    }

    /**
     * The node rows and scan decision of one node of a bulk restore ({@see writeRestoredNodeRows()},
     * {@see writeScanDecisionOfRestoredNode()}); its blobs, counters and change follow after all nodes
     * ({@see applyBulkAction()}). Returns the ids of the nodes whose blobs without a scan record go back into the scan.
     *
     * @return int[]
     * @throws BadRequestException
     */
    protected function writeRestoredNodeRowsOfBulk(DriveNode $driveNode, DriveNodeCounts $restoredCounts, DriveNodeBulkResult $driveNodeBulkResult): array
    {
        static::requireRestorableInBulk($driveNode);
        $this->requireWriteRight($driveNode);
        $parentNode = $this->writeRestoredNodeRows($driveNode, $restoredCounts);
        $nodeIdsToScan = $this->writeScanDecisionOfRestoredNode($driveNode, $parentNode);
        $driveNodeBulkResult->processedCount++;
        $driveNode->isFolder() ? $driveNodeBulkResult->folderCount++ : $driveNodeBulkResult->fileCount++;
        return $nodeIdsToScan;
    }

    /**
     * A node a bulk restore takes: in the trash on its own (one trashed with its folder comes back with the folder)
     *
     * @throws BadRequestException
     */
    protected static function requireRestorableInBulk(DriveNode $driveNode): void
    {
        if (!$driveNode->isTrashed()) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_NOT_TRASHED, 'not in the trash');
        }
        if ($driveNode->trashedWithNodeId !== null) {
            throw DriveServiceBadRequestException::withReason(DriveNodeBulkSkipWithCode::REASON_TRASHED_WITH_FOLDER, 'trashed with its folder: restore the folder');
        }
    }

    /**
     * Takes the row lock of a folder before a name in it is claimed or given back (a new file or folder, a move in or
     * out, a restore, a trash), held until the transaction ends: writes into one folder claim their names one after the
     * other, and every write locks in one order: the folder first, then its children (by id where several), then the
     * space's counters. Without it two writes into one folder met in a circle: both held the folder FOR SHARE
     * ({@see requireWritableFolder()}) and then both wanted to update its child count, or one waited for the other's
     * new name in the unique index while holding the child count: a deadlock. Taken BEFORE
     * {@see requireWritableFolder()} (whose shared lock it then already covers).
     *
     * `FOR NO KEY UPDATE`: a write of a child elsewhere (its foreign key to the folder) never waits for it. Without an
     * open transaction the lock ends with its statement (the work after it runs on its own anyway).
     */
    public function lockFolderForNameClaim(DriveNode $folderNode): void
    {
        $this->lockFoldersForNameClaim([(int)$folderNode->id]);
    }

    /**
     * {@see lockFolderForNameClaim()} for several folders, in the order of their ids (a move locks the folder it leaves
     * and the one it enters)
     *
     * @param int[] $folderNodeIds
     */
    public function lockFoldersForNameClaim(array $folderNodeIds): void
    {
        $folderNodeIds = array_values(array_unique(array_filter(array_map('intval', $folderNodeIds), static fn(int $folderNodeId): bool => $folderNodeId > 0)));
        if ($folderNodeIds === []) {
            return;
        }
        sort($folderNodeIds);
        EntityManagerFactory::getInstance()->getConnection()->executeQuery(
            'SELECT "id" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "id" IN (' . implode(',', $folderNodeIds) . ') ORDER BY "id" FOR NO KEY UPDATE'
        )->free();
    }

    /** Moves the live child counter of a folder */
    public function adjustChildCount(int $folderNodeId, int $delta): void
    {
        if ($folderNodeId <= 0 || $delta === 0) {
            return;
        }
        DBDriveNode::createQueryBuilder()
            ->update(DBDriveNode::BASE_ORM_MODEL, 'node')
            ->set('node.childCount', 'CASE WHEN node.childCount + :delta > 0 THEN node.childCount + :delta ELSE 0 END')
            ->where('node.id = :folderNodeId')
            ->setParameter('delta', $delta)
            ->setParameter('folderNodeId', $folderNodeId)
            ->getQuery()->execute();
    }

    /**
     * The file or folder a pasted location names, under the caller's rights ({@see DriveLocationReference}): a path in
     * `$requestedDriveSpace`, `drive/<nodeId>` or a mount path of another space (the answer then carries that space).
     * A trashed node is resolved by reference for the INTERNAL audience only; a path never reaches the trash.
     *
     * @throws DriveLocationNotFoundException the walk stopped: the missing segment and the deepest existing folder
     * @throws BadRequestException a path that leaves its folder (`..`) or is nested too deep
     */
    public function resolveLocation(DriveSpace $requestedDriveSpace, string $location): DriveLocationResolution
    {
        $driveLocationReference = DriveLocationReference::fromLocation($location);
        $driveSpacesService = $this->getDriveSpacesService();
        if ($driveLocationReference->isNodeReference()) {
            return $this->resolveNodeReference($driveLocationReference);
        }
        $driveSpace = $requestedDriveSpace;
        $path = $driveLocationReference->path;
        if ($driveLocationReference->mountName !== null) {
            $mountedDriveSpace = $driveSpacesService->findReadableSpaceByMountName($driveLocationReference->mountName);
            if ($mountedDriveSpace !== null) {
                $driveSpace = $mountedDriveSpace;
            } elseif ($driveLocationReference->pathWhenMountIsUnknown !== null) {
                $path = $driveLocationReference->pathWhenMountIsUnknown;
            } else {
                throw DriveLocationNotFoundException::forMissingSegment(null, $path, $driveLocationReference->mountName, null);
            }
        }
        $currentNode = $this->findRootNode($driveSpace);
        if ($currentNode === null) {
            throw DriveLocationNotFoundException::forMissingSegment((int)$driveSpace->id, $path, '/', null);
        }
        foreach (static::splitPath($path) as $pathSegment) {
            $childNode = $currentNode->isFolder() ? $this->findChildByName($currentNode, $pathSegment) : null;
            if ($childNode === null) {
                $deepestFolderNode = $currentNode->isFolder() ? $currentNode : null;
                throw DriveLocationNotFoundException::forMissingSegment(
                    (int)$driveSpace->id,
                    $path,
                    $pathSegment,
                    $deepestFolderNode !== null ? $this->buildListItemOfNode($deepestFolderNode, $driveSpace) : null
                );
            }
            $currentNode = $childNode;
        }
        $driveLocationResolution = new DriveLocationResolution();
        $driveLocationResolution->driveSpace = $driveSpace;
        $driveLocationResolution->driveNode = $currentNode;
        $driveLocationResolution->path = $this->buildPath($currentNode);
        return $driveLocationResolution;
    }

    /**
     * The node of a reference `drive/<nodeId>` in any space the caller may read.
     *
     * @throws DriveLocationNotFoundException
     */
    protected function resolveNodeReference(DriveLocationReference $driveLocationReference): DriveLocationResolution
    {
        $reference = 'drive/' . $driveLocationReference->driveNodeId;
        $driveNode = $this->find((int)$driveLocationReference->driveNodeId, false);
        $driveSpace = $driveNode instanceof DriveNode
            ? $this->getDriveSpacesService()->findSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_READ)
            : null;
        $isHiddenFromAudience = $driveNode instanceof DriveNode && $driveNode->isTrashed()
            && $this->getDriveSpacesService()->getCurrentAudience() !== DriveSpace::AUDIENCE_INTERNAL;
        if (!$driveNode instanceof DriveNode || $driveSpace === null || $isHiddenFromAudience) {
            throw DriveLocationNotFoundException::forMissingSegment(null, null, $reference, null);
        }
        $driveLocationResolution = new DriveLocationResolution();
        $driveLocationResolution->driveSpace = $driveSpace;
        $driveLocationResolution->driveNode = $driveNode;
        $driveLocationResolution->path = $this->buildPath($driveNode);
        return $driveLocationResolution;
    }

    /** One node as a file manager draws it */
    public function buildListItemOfNode(DriveNode $driveNode, DriveSpace $driveSpace): ?DriveNodeListItem
    {
        $driveNodes = new DriveNodes();
        $driveNodes->add($driveNode);
        return $this->buildListItems($driveNodes, $driveSpace)->first();
    }

    /**
     * The host's deep link into its drive screen for a file or folder (`CloudDrive.Server.settings.adminLinkTemplate`); null
     * when no template is set. A file links to its folder with the file opened.
     *
     * @param string|null $path the node's path when the caller has it already
     */
    public function buildAdminLink(DriveNode $driveNode, ?string $path = null): ?string
    {
        $adminLinkTemplate = $this->getAdminLinkTemplate();
        if ($adminLinkTemplate === null) {
            return null;
        }
        $folderNodeId = $driveNode->isFolder() ? (int)$driveNode->id : ($driveNode->parentNodeId !== null ? (int)$driveNode->parentNodeId : null);
        return static::fillAdminLinkTemplate(
            $adminLinkTemplate,
            (int)$driveNode->driveSpaceId,
            (int)$driveNode->id,
            $folderNodeId,
            $path ?? $this->buildPath($driveNode)
        );
    }

    /** `CloudDrive.Server.settings.adminLinkTemplate`, null when unset or empty */
    public function getAdminLinkTemplate(): ?string
    {
        $adminLinkTemplate = DriveServerSettings::get('settings.adminLinkTemplate');
        return is_string($adminLinkTemplate) && trim($adminLinkTemplate) !== '' ? trim($adminLinkTemplate) : null;
    }

    /**
     * Fills a link template: `{spaceId}`, `{nodeId}`, `{folderNodeId}` (empty when unknown) and `{path}` (the path with
     * a leading slash, URL-encoded as one value).
     */
    public static function fillAdminLinkTemplate(string $adminLinkTemplate, int $driveSpaceId, ?int $driveNodeId, ?int $folderNodeId, string $path): string
    {
        return strtr($adminLinkTemplate, [
            '{spaceId}' => (string)$driveSpaceId,
            '{nodeId}' => $driveNodeId !== null ? (string)$driveNodeId : '',
            '{folderNodeId}' => $folderNodeId !== null ? (string)$folderNodeId : '',
            '{path}' => rawurlencode('/' . ltrim($path, '/')),
        ]);
    }

    /**
     * @return string[] The names of a path, without empty segments
     * @throws BadRequestException
     */
    public static function splitPath(string $path): array
    {
        $pathSegments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $pathSegment) {
            if ($pathSegment === '' || $pathSegment === '.') {
                continue;
            }
            if ($pathSegment === '..') {
                throw new BadRequestException(sprintf('"%s" leaves its folder (..).', $path));
            }
            $pathSegments[] = $pathSegment;
        }
        if (count($pathSegments) > self::MAX_PATH_DEPTH) {
            throw new BadRequestException(sprintf('"%s" is nested deeper than %d folders.', $path, self::MAX_PATH_DEPTH));
        }
        return $pathSegments;
    }

    /**
     * Whether a node named `$name` in `$folderNode` is a system node: the folder is one, or the node is a folder at the
     * root under a configured system folder name (the rule of {@see createFolder()})
     */
    public function isSystemLocation(DriveNode $folderNode, string $name, bool $isFolder): bool
    {
        return (bool)$folderNode->isSystem || ($isFolder && $folderNode->isRoot() && $this->isSystemFolderName($name));
    }

    /**
     * Marks a node and everything below it (live or trashed) as system nodes, e.g. after a move into a system folder.
     * A move out of a system folder clears it again ({@see unmarkSubtreeLeavingSystemFolder()}).
     */
    public function markSubtreeAsSystem(DriveNode $driveNode): void
    {
        $tableName = DBDriveNodeModel::getTableName();
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'WITH RECURSIVE "subtree" AS (
                 SELECT "id" FROM "' . $tableName . '" WHERE "id" = :nodeId
                 UNION ALL
                 SELECT "child"."id" FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
             )
             UPDATE "' . $tableName . '" "marked" SET "isSystem" = TRUE FROM "subtree" WHERE "marked"."id" = "subtree"."id" AND "marked"."isSystem" = FALSE',
            ['nodeId' => (int)$driveNode->id]
        );
        $driveNode->isSystem = true;
        DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveNode::class, (int)$driveNode->id);
        DoctrineEntityRegistry::getInstance()->forgetSetsOfRepoClass(DBDriveNodes::class);
    }

    /**
     * A node that left its system folder for an ordinary place: it and everything below it lose `isSystem` (shown in
     * lists, never expired: the system folder's rule no longer applies and their `expiresAt` is cleared), and every blob
     * of their versions that was released without a scan, or whose scan nothing records (a blob of 0.4.0 and older), goes back to PENDING and
     * into the ingest like a fresh upload: nobody reads it until the scan released it ({@see requeueUnscannedBlobsOfNodes()}).
     *
     * @return int[] the ids of the unmarked nodes
     */
    public function unmarkSubtreeLeavingSystemFolder(DriveNode $driveNode): array
    {
        $unmarkedNodeIds = $this->writeUnmarkOfSubtreeLeavingSystemFolder($driveNode);
        $this->requeueUnscannedBlobsOfNodes($unmarkedNodeIds);
        return $unmarkedNodeIds;
    }

    /**
     * The node rows of {@see unmarkSubtreeLeavingSystemFolder()}: `isSystem` and `expiresAt` cleared on the node and its
     * subtree; locks no blob (a bulk restore puts the blobs of all its nodes back into the scan in one pass)
     *
     * @return int[] the ids of the unmarked nodes
     */
    protected function writeUnmarkOfSubtreeLeavingSystemFolder(DriveNode $driveNode): array
    {
        $tableName = DBDriveNodeModel::getTableName();
        $unmarkedNodeIds = array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'WITH RECURSIVE "subtree" AS (
                 SELECT "id" FROM "' . $tableName . '" WHERE "id" = :nodeId
                 UNION ALL
                 SELECT "child"."id" FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
             )
             UPDATE "' . $tableName . '" "unmarked" SET "isSystem" = FALSE, "expiresAt" = NULL FROM "subtree" WHERE "unmarked"."id" = "subtree"."id" AND "unmarked"."isSystem" = TRUE
             RETURNING "unmarked"."id"',
            ['nodeId' => (int)$driveNode->id]
        ));
        $driveNode->isSystem = false;
        $driveNode->expiresAt = null;
        DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveNode::class, (int)$driveNode->id);
        DoctrineEntityRegistry::getInstance()->forgetSetsOfRepoClass(DBDriveNodes::class);
        return $unmarkedNodeIds;
    }

    /**
     * The ids of a node and everything below it (live or trashed)
     *
     * @return int[]
     */
    public function findSubtreeNodeIds(DriveNode $driveNode): array
    {
        $tableName = DBDriveNodeModel::getTableName();
        return array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'WITH RECURSIVE "subtree" AS (
                 SELECT "id" FROM "' . $tableName . '" WHERE "id" = :nodeId
                 UNION ALL
                 SELECT "child"."id" FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
             )
             SELECT "id" FROM "subtree"',
            ['nodeId' => (int)$driveNode->id]
        ));
    }

    /**
     * Puts every RELEASED blob of the versions of these nodes whose scan is not recorded (`scanLimitBytes` null: released
     * without a scan in a system folder, or ingested by 0.4.0 or older without the record, see
     * {@see DriveBlobsService::buildRecordedScanCondition()}; with the scanner `none` every released blob counts as
     * recorded and nothing is put back) back to PENDING and sends its ingest with the scan (one
     * version per blob; the release of a blob serves every version on it). A blob another node still shows is
     * unreadable there too until the scan released it. The state change belongs to the caller's transaction; the
     * ingest is sent after the commit ({@see DriveAfterCommitService}): a failed send leaves the blob PENDING for the
     * maintenance's lost-ingest pass, and a rolled back move sends nothing. Every blob of these nodes without a scan
     * record (also a PENDING one) is locked FOR UPDATE until the caller's transaction ends, the lock an ingest takes
     * before it checks a release without the scan ({@see requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()}).
     *
     * `$onlyBlobIds` (the recheck of {@see requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()}) restricts it to
     * blobs the caller locked already in the order of their ids: a blob outside them is left to its own check and the
     * maintenance's pass, never locked after the others.
     *
     * @param int[] $driveNodeIds
     * @param int[]|null $onlyBlobIds
     * @return int[] the ids of the blobs put back into the scan
     */
    public function requeueUnscannedBlobsOfNodes(array $driveNodeIds, ?array $onlyBlobIds = null): array
    {
        if ($driveNodeIds === []) {
            return [];
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $blobTableName = DBDriveBlobModel::getTableName();
        $notRecordedCondition = 'NOT (' . $this->getDriveBlobsService()->buildRecordedVerdictCondition('blob') . ')';
        $versionIdsByBlobId = $this->findUnrecordedBlobVersionIdsOfNodes($driveNodeIds);
        if ($onlyBlobIds !== null) {
            $versionIdsByBlobId = array_intersect_key($versionIdsByBlobId, array_flip(array_map('intval', $onlyBlobIds)));
        }
        // locked in the order of their ids (two moves never wait for each other in a circle), then read again: an
        // ingest that releases a blob without the scan checks where the blob is shown under the same lock
        // ({@see requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()}), so either this transaction sees its
        // release, or the ingest sees this transaction's committed move — never neither (write skew)
        $releasedBlobIds = [];
        foreach (array_chunk(array_keys($versionIdsByBlobId), 500) as $driveBlobIdsChunk) {
            $lockedRows = $connection->fetchAllAssociative(
                'SELECT "blob"."id", "blob"."state" FROM "' . $blobTableName . '" "blob"
                 WHERE "blob"."id" IN (' . implode(',', array_map('intval', $driveBlobIdsChunk)) . ') AND ' . $notRecordedCondition . '
                 ORDER BY "blob"."id" FOR UPDATE OF "blob"'
            );
            foreach ($lockedRows as $lockedRow) {
                if ($lockedRow['state'] === DriveBlob::STATE_RELEASED) {
                    $releasedBlobIds[(int)$lockedRow['id']] = (int)$lockedRow['id'];
                }
            }
        }
        $requeuedBlobIds = [];
        $requeuedVersionIds = [];
        foreach (array_intersect_key($versionIdsByBlobId, $releasedBlobIds) as $driveBlobId => $driveFileVersionId) {
            // compare and set: a blob another process changed meanwhile is left to it; `updated` starts the wait the
            // lost-ingest pass measures
            $changedRows = $connection->executeStatement(
                'UPDATE "' . $blobTableName . '" SET "state" = :pendingState, "updated" = NOW() WHERE "id" = :blobId AND "state" = :releasedState',
                ['pendingState' => DriveBlob::STATE_PENDING, 'releasedState' => DriveBlob::STATE_RELEASED, 'blobId' => $driveBlobId]
            );
            if ($changedRows !== 1) {
                continue;
            }
            DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveBlob::class, $driveBlobId);
            $requeuedBlobIds[] = $driveBlobId;
            $requeuedVersionIds[] = $driveFileVersionId;
        }
        if ($requeuedVersionIds !== []) {
            $this->getDriveBlobsService()->getDriveAfterCommitService()->runAfterCommit($this->sendIngestOfRequeuedVersions(...), $requeuedVersionIds);
        }
        return $requeuedBlobIds;
    }

    /**
     * The check after a release without the scan, and after a restore of a version: when the blob is RELEASED without
     * a scan record and a node shows it where scanning is required now
     * ({@see findNodeIdsShowingBlobWhereContentIsScanned()}), it goes back to PENDING and its ingest with the scan is
     * sent after the commit ({@see requeueUnscannedBlobsOfNodes()}). The blob's row is locked FOR UPDATE before the
     * nodes are read, together with the other blobs without a scan record of the nodes showing it and in the order of
     * their ids, as a move and a restore lock them (never the blob first): a move or a restore that changes where the
     * blob is shown holds that lock until it commits, so the nodes read here are its committed ones, or it reads this
     * release itself. Runs in a transaction of its own (a
     * savepoint inside an open one); without an open transaction the ingest is sent right after the commit.
     *
     * @return bool true when the blob was put back into the scan
     */
    public function requeueReleasedUnscannedBlobIfShownWhereContentIsScanned(int $driveBlobId): bool
    {
        if ($this->getDriveBlobsService()->isScanSwitchedOff()) {
            return false;
        }
        $isOutermostTransaction = !EntityManagerFactory::getInstance()->getConnection()->isTransactionActive();
        $isRequeued = (bool)$this->getDriveTransactionsService()->runInTransaction($this->writeRequeueOfReleasedUnscannedBlob(...), $driveBlobId);
        if ($isOutermostTransaction) {
            $this->getDriveBlobsService()->getDriveAfterCommitService()->runPending();
        }
        return $isRequeued;
    }

    /**
     * {@see requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()} inside its transaction. The blob is never locked
     * on its own before the others: the blob and every blob without a scan record of the nodes that show it are locked
     * together in the order of their ids (the order of {@see requeueUnscannedBlobsOfNodes()}, which a move and a restore
     * take), and only then are its state and the nodes showing it read. A blob those nodes gained after the lock (a new
     * upload, a restored version) is left to its own check.
     */
    protected function writeRequeueOfReleasedUnscannedBlob(int $driveBlobId): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $lockedBlobIds = array_keys($this->findUnrecordedBlobVersionIdsOfNodes($this->findNodeIdsShowingBlob($driveBlobId)));
        $lockedBlobIds[] = $driveBlobId;
        $lockedBlobIds = array_values(array_unique($lockedBlobIds));
        sort($lockedBlobIds);
        foreach (array_chunk($lockedBlobIds, 500) as $driveBlobIdsChunk) {
            $connection->fetchFirstColumn(
                'SELECT "blob"."id" FROM "' . DBDriveBlobModel::getTableName() . '" "blob"
                 WHERE "blob"."id" IN (' . implode(',', array_map('intval', $driveBlobIdsChunk)) . ') ORDER BY "blob"."id" FOR UPDATE OF "blob"'
            );
        }
        $lockedRow = $connection->fetchAssociative(
            'SELECT "blob"."state", (' . $this->getDriveBlobsService()->buildRecordedVerdictCondition('blob') . ') AS "isScanRecorded"
             FROM "' . DBDriveBlobModel::getTableName() . '" "blob" WHERE "blob"."id" = :blobId',
            ['blobId' => $driveBlobId]
        );
        if (!is_array($lockedRow) || $lockedRow['state'] !== DriveBlob::STATE_RELEASED || (bool)$lockedRow['isScanRecorded']) {
            return false;
        }
        $scannedNodeIds = $this->findNodeIdsShowingBlobWhereContentIsScanned($driveBlobId);
        if ($scannedNodeIds === []) {
            return false;
        }
        return in_array($driveBlobId, $this->requeueUnscannedBlobsOfNodes($scannedNodeIds, $lockedBlobIds), true);
    }

    /**
     * Every blob without a scan record (`scanLimitBytes` null, {@see DriveBlobsService::buildRecordedScanCondition()})
     * of the versions of these nodes, in ANY state (a PENDING one may be released without the scan by an ingest that
     * runs right now), with the first version on it; ordered by the blob's id. Reads, locks nothing.
     *
     * @param int[] $driveNodeIds
     * @return int[] the version id by blob id
     */
    protected function findUnrecordedBlobVersionIdsOfNodes(array $driveNodeIds): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $blobTableName = DBDriveBlobModel::getTableName();
        $notRecordedCondition = 'NOT (' . $this->getDriveBlobsService()->buildRecordedVerdictCondition('blob') . ')';
        $versionIdsByBlobId = [];
        foreach (array_chunk(array_values(array_unique($driveNodeIds)), 500) as $driveNodeIdsChunk) {
            $rows = $connection->fetchAllAssociative(
                'SELECT "version"."driveBlobId", MIN("version"."id") AS "versionId" FROM "' . DBDriveFileVersionModel::getTableName() . '" "version"
                    JOIN "' . $blobTableName . '" "blob" ON "blob"."id" = "version"."driveBlobId"
                 WHERE "version"."driveNodeId" IN (' . implode(',', array_map('intval', $driveNodeIdsChunk)) . ') AND ' . $notRecordedCondition . '
                 GROUP BY "version"."driveBlobId"'
            );
            foreach ($rows as $row) {
                $versionIdsByBlobId[(int)$row['driveBlobId']] = (int)$row['versionId'];
            }
        }
        ksort($versionIdsByBlobId);
        return $versionIdsByBlobId;
    }

    /**
     * The ids of the nodes a version not in the trash shows the blob in, wherever they lie (live or trashed nodes)
     *
     * @return int[]
     */
    protected function findNodeIdsShowingBlob(int $driveBlobId): array
    {
        return array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT "version"."driveNodeId" FROM "' . DBDriveFileVersionModel::getTableName() . '" "version"
             WHERE "version"."driveBlobId" = :driveBlobId AND "version"."trashedAt" IS NULL',
            ['driveBlobId' => $driveBlobId]
        ));
    }

    /**
     * Sends the ingest with the scan of the versions {@see requeueUnscannedBlobsOfNodes()} put back (after the commit).
     * A version whose send fails is left to the maintenance (its blob stays PENDING); the others are still sent.
     *
     * @param int[] $driveFileVersionIds
     */
    protected function sendIngestOfRequeuedVersions(array $driveFileVersionIds): void
    {
        $failure = null;
        foreach ($driveFileVersionIds as $driveFileVersionId) {
            try {
                $driveFileVersion = $this->getDriveVersionsService()->find($driveFileVersionId, false);
                if ($driveFileVersion instanceof DriveFileVersion) {
                    $this->getDriveVersionsService()->ingestVersion($driveFileVersion, true, null, null, true);
                }
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure !== null) {
            // logged by the after-commit work as a warning; the lost-ingest pass of the maintenance sends it again
            throw $failure;
        }
    }

    /**
     * Whether a file written at this node (a folder, or the file itself) goes through the malware scan: always outside
     * a system folder; inside one by the `scan` option of the root system folder it lies in (`work` false, `.agent`
     * true). A system node below no configured folder (a folder removed from `systemFolders`) is scanned: the safer
     * default, nothing says it may skip the scan.
     */
    public function isContentScannedAt(?DriveNode $driveNode): bool
    {
        if (!$driveNode instanceof DriveNode || !(bool)$driveNode->isSystem) {
            return true;
        }
        return $this->isContentScannedInSystemNode((int)$driveNode->id);
    }

    /**
     * {@see isContentScannedAt()} for a node known to be a system node: by the `scan` option of its root system folder,
     * true below a folder that is not (or no longer) configured
     */
    protected function isContentScannedInSystemNode(int $driveNodeId): bool
    {
        $systemFolderName = $this->findSystemFolderNameOfNodeId($driveNodeId);
        $driveSystemFolderSettings = $systemFolderName !== null ? DriveSystemFolderSettingsList::fromConfig()->findByName($systemFolderName) : null;
        return $driveSystemFolderSettings === null || $driveSystemFolderSettings->scan;
    }

    /**
     * The nodes that show a blob where its content must be scanned, decided now (the ingest's view, not the one of the
     * write): of every version on the blob that is not in the trash on its own, the node when it lies outside a
     * system folder, in a system folder with `scan` (or one no longer configured), or when the version holds content
     * of a third party (`isContentUntrusted`). A node in the trash counts by the place it would be restored to. Empty:
     * every node that shows the blob lies in a system folder without the scan (`work/`), the only place a release
     * without a scan is allowed.
     *
     * @return int[]
     */
    public function findNodeIdsShowingBlobWhereContentIsScanned(int $driveBlobId): array
    {
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT "node"."id", "node"."isSystem", COALESCE("version"."isContentUntrusted", FALSE) AS "isContentUntrusted"
             FROM "' . DBDriveFileVersionModel::getTableName() . '" "version"
                JOIN "' . DBDriveNodeModel::getTableName() . '" "node" ON "node"."id" = "version"."driveNodeId"
             WHERE "version"."driveBlobId" = :driveBlobId AND "version"."trashedAt" IS NULL',
            ['driveBlobId' => $driveBlobId]
        );
        $scannedNodeIds = [];
        $isScannedBySystemNodeId = [];
        foreach ($rows as $row) {
            $driveNodeId = (int)$row['id'];
            if ((bool)$row['isContentUntrusted'] || !(bool)$row['isSystem']) {
                $scannedNodeIds[$driveNodeId] = $driveNodeId;
                continue;
            }
            $isScannedBySystemNodeId[$driveNodeId] ??= $this->isContentScannedInSystemNode($driveNodeId);
            if ($isScannedBySystemNodeId[$driveNodeId]) {
                $scannedNodeIds[$driveNodeId] = $driveNodeId;
            }
        }
        return array_values($scannedNodeIds);
    }

    /** True when a node shows the blob where its content must be scanned ({@see findNodeIdsShowingBlobWhereContentIsScanned()}) */
    public function isBlobShownWhereContentIsScanned(int $driveBlobId): bool
    {
        return $this->findNodeIdsShowingBlobWhereContentIsScanned($driveBlobId) !== [];
    }

    /**
     * The name of the root folder the node lies in (the node itself when it is a root folder), as stored now; null for
     * the root. For a system node it is the name of its system folder.
     */
    public function findSystemFolderNameOf(DriveNode $driveNode): ?string
    {
        return $this->findSystemFolderNameOfNodeId((int)$driveNode->id);
    }

    /** {@see findSystemFolderNameOf()} by the node's id */
    public function findSystemFolderNameOfNodeId(int $driveNodeId): ?string
    {
        $tableName = DBDriveNodeModel::getTableName();
        $rootFolderName = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'WITH RECURSIVE "ancestors" AS (
                 SELECT "id", "parentNodeId", "name" FROM "' . $tableName . '" WHERE "id" = :nodeId
                 UNION ALL
                 SELECT "parent"."id", "parent"."parentNodeId", "parent"."name" FROM "' . $tableName . '" "parent" JOIN "ancestors" ON "parent"."id" = "ancestors"."parentNodeId"
             )
             SELECT "ancestors"."name" FROM "ancestors" JOIN "' . $tableName . '" "root" ON "root"."id" = "ancestors"."parentNodeId" WHERE "root"."parentNodeId" IS NULL LIMIT 1',
            ['nodeId' => $driveNodeId]
        );
        return is_string($rootFolderName) ? $rootFolderName : null;
    }

    /** True for a name configured as a system folder (`work`, `.agent`) at the root */
    public function isSystemFolderName(string $name): bool
    {
        $systemFolders = DriveServerSettings::get('settings.systemFolders');
        return is_array($systemFolders) && array_key_exists($name, $systemFolders);
    }

    /**
     * @throws BadRequestException
     */
    protected function requireWriteRight(DriveNode $driveNode): void
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
    }

    protected function isNodeOrAncestor(DriveNode $possibleAncestorNode, DriveNode $driveNode): bool
    {
        $currentNode = $driveNode;
        $depth = 0;
        while ($currentNode !== null && $depth < self::MAX_PATH_DEPTH) {
            if ($currentNode->id === $possibleAncestorNode->id) {
                return true;
            }
            if ($currentNode->isRoot()) {
                return false;
            }
            $parentNode = $this->find((int)$currentNode->parentNodeId, false);
            $currentNode = $parentNode instanceof DriveNode ? $parentNode : null;
            $depth++;
        }
        return false;
    }

    /**
     * Trashes a node; a folder takes every live node of its whole subtree along in one statement (a recursive CTE, no
     * page limit), each marked as trashed with this folder.
     */
    protected function markTrashed(DriveNode $driveNode, ?int $trashedWithNodeId, DriveNodeCounts $trashedCounts): void
    {
        $trashedAt = DateTime::fromTimestamp(time());
        $trashedByPrincipalKey = $this->findActingPrincipalKey();
        if ($driveNode->isFolder()) {
            $tableName = DBDriveNodeModel::getTableName();
            $trashedNodeTypes = EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
                'WITH RECURSIVE "subtree" AS (
                     SELECT "id" FROM "' . $tableName . '" WHERE "parentNodeId" = :rootNodeId AND "trashedAt" IS NULL
                     UNION ALL
                     SELECT "child"."id" FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id" WHERE "child"."trashedAt" IS NULL
                 )
                 UPDATE "' . $tableName . '" "trashed" SET "trashedAt" = :trashedAt, "trashedByPrincipalKey" = :trashedBy,
                     "trashedWithNodeId" = :trashedWith, "nameSlot" = :slotPrefix || "trashed"."id", "updated" = NOW()
                 FROM "subtree" WHERE "trashed"."id" = "subtree"."id"
                 RETURNING "trashed"."nodeType"',
                [
                    'rootNodeId' => (int)$driveNode->id,
                    'trashedAt' => $trashedAt->format('Y-m-d H:i:s'),
                    'trashedBy' => $trashedByPrincipalKey,
                    'trashedWith' => $trashedWithNodeId ?? (int)$driveNode->id,
                    'slotPrefix' => DriveNode::TRASHED_NAME_SLOT_PREFIX,
                ]
            );
            foreach ($trashedNodeTypes as $trashedNodeType) {
                $trashedNodeType === DriveNode::NODE_TYPE_FOLDER ? $trashedCounts->folderCount++ : $trashedCounts->fileCount++;
            }
            $trashedCounts->folderCount++;
        } else {
            $trashedCounts->fileCount++;
        }
        $driveNode->trashedAt = $trashedAt;
        $driveNode->trashedByPrincipalKey = $trashedByPrincipalKey;
        $driveNode->trashedWithNodeId = $trashedWithNodeId;
        $driveNode->nameSlot = DriveNode::buildTrashedNameSlot((int)$driveNode->id);
        $driveNode->updatePartialIgnoringRights('trashedAt', 'trashedByPrincipalKey', 'trashedWithNodeId', 'nameSlot');
    }

    protected function markRestored(DriveNode $driveNode, int $restoredWithNodeId, string $restoredName, DriveNodeCounts $restoredCounts): void
    {
        $driveNode->trashedAt = null;
        $driveNode->trashedByPrincipalKey = null;
        $driveNode->trashedWithNodeId = null;
        $driveNode->name = $restoredName;
        $driveNode->nameSlot = $restoredName;
        $driveNode->nameFolded = DriveNode::foldName($restoredName);
        $driveNode->updatePartialIgnoringRights('trashedAt', 'trashedByPrincipalKey', 'trashedWithNodeId', 'name', 'nameSlot', 'nameFolded', 'parentNodeId');
        if ($driveNode->isFolder()) {
            $restoredCounts->folderCount++;
            $repoClass = $this->getEntitySetRepoClassInstance();
            $queryBuilder = $repoClass::createQueryBuilder(true);
            $alias = $repoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.parentNodeId = :parentNodeId")
                ->andWhere("{$alias}.trashedWithNodeId = :trashedWithNodeId")
                ->setParameter('parentNodeId', (int)$driveNode->id)
                ->setParameter('trashedWithNodeId', $restoredWithNodeId);
            $childNodes = $repoClass->find($queryBuilder, false);
            foreach (($childNodes instanceof DriveNodes ? $childNodes->getElements() : []) as $childNode) {
                $this->markRestored($childNode, $restoredWithNodeId, (string)$childNode->name, $restoredCounts);
            }
        } else {
            $restoredCounts->fileCount++;
        }
    }

    /** The acting account ({@see DriveChangesService::findActingPrincipalKeyOfCurrentCaller()}, the one hook a host overrides) */
    protected function findActingPrincipalKey(): ?string
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService->findActingPrincipalKeyOfCurrentCaller();
    }

    /** The account the acting account acts for ({@see DriveChangesService::findOnBehalfOfPrincipalKeyOfCurrentCaller()}) */
    protected function findOnBehalfOfPrincipalKey(): ?string
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService->findOnBehalfOfPrincipalKeyOfCurrentCaller();
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveTransactionsService(): DriveTransactionsService
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $driveOfficeRenditionsService;
    }

    protected function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }

    /**
     * Gives the files whose current version is on `$driveBlob` the blob's content type where their own type is unknown
     * (missing or `application/octet-stream`).
     */
    public function applyContentTypeOfBlob(DriveBlob $driveBlob): void
    {
        if ($driveBlob->id === null || DriveBlobsService::isContentTypeUnknown($driveBlob->contentType)) {
            return;
        }
        $versionModelClass = DBDriveFileVersion::BASE_ORM_MODEL;
        DBDriveNode::createQueryBuilder()
            ->update(DBDriveNode::BASE_ORM_MODEL, 'node')
            ->set('node.contentType', ':contentType')->setParameter('contentType', (string)$driveBlob->contentType)
            ->where("node.currentVersionId IN (SELECT blobVersion.id FROM {$versionModelClass} blobVersion WHERE blobVersion.driveBlobId = :driveBlobId)")
            ->setParameter('driveBlobId', (int)$driveBlob->id)
            ->andWhere("(node.contentType IS NULL OR node.contentType = '' OR node.contentType = :opaqueContentType)")
            ->setParameter('opaqueContentType', UntrustedContentHeaders::OPAQUE_CONTENT_TYPE)
            ->getQuery()->execute();
    }

    /**
     * The name of a file that has a version on `$driveBlob` (any space, trashed files included), for telling the
     * blob's type from its bytes; null when no file has one.
     */
    public function findFileNameOfBlob(DriveBlob $driveBlob): ?string
    {
        if ($driveBlob->id === null) {
            return null;
        }
        $versionModelClass = DBDriveFileVersion::BASE_ORM_MODEL;
        $nodeAlias = DBDriveNode::getBaseModelAlias();
        $fileNames = DBDriveNode::createQueryBuilder(true)
            ->select("{$nodeAlias}.name")
            ->andWhere("{$nodeAlias}.id IN (SELECT blobVersion.driveNodeId FROM {$versionModelClass} blobVersion WHERE blobVersion.driveBlobId = :driveBlobId)")
            ->setParameter('driveBlobId', (int)$driveBlob->id)
            ->setMaxResults(1)
            ->getQuery()->getSingleColumnResult();
        return isset($fileNames[0]) && is_string($fileNames[0]) && $fileNames[0] !== '' ? $fileNames[0] : null;
    }
}

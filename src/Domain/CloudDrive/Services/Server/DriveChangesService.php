<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvent;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvents;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveChangeEventListItem;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventListItems;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvents;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEvent;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEvents;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEventModel;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventPayload;
use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveFeedCursor;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceModel;
use DDD\Infrastructure\Services\DDDService;

/**
 * The change feed of the spaces: every create, version, move, rename, trash, restore, copy and purge is one event.
 * Two cursors (docs/api.md 3.4):
 * - per space, `spaceSeq`: taken from the space row inside the writing transaction (`changeSeq + 1 … RETURNING`); the
 *   row lock makes the numbers gapless and in commit order (working copies pull by it, I11);
 * - over all spaces, `(txid, id)`: every event stores its writing transaction (`pg_current_xact_id()`); a reader takes
 *   only events whose transaction lies below `pg_snapshot_xmin(pg_current_snapshot())`, so a transaction that commits
 *   late never falls behind a cursor (J1, the hosts' consumers).
 *
 * @method DriveChangeEvent|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBDriveChangeEvent getEntityRepoClassInstance()
 * @method DBDriveChangeEvents getEntitySetRepoClassInstance()
 */
class DriveChangesService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveChangeEvent::class;

    public const int MAX_CHANGES_PER_PAGE = 5000;

    public const int DEFAULT_NODE_HISTORY_LIMIT = 20;

    public const int MAX_NODE_HISTORY_LIMIT = 200;

    /** @var string Event of an asynchronous transfer's step 1 (docs/api.md 3.3) */
    public const string EVENT_TRANSFER_PREPARED = 'TRANSFER_PREPARED';

    /** @var string Event of an erased space, kept after the space's rows are gone (docs/api.md 3.3) */
    public const string EVENT_SPACE_ERASED = 'SPACE_ERASED';

    /** @var string[] The types a host's consumer acts on (docs/api.md 3.3) */
    public const array HOST_CONSUMED_EVENT_TYPES = [DriveChangeEvent::EVENT_PURGED, self::EVENT_SPACE_ERASED, self::EVENT_TRANSFER_PREPARED];

    /**
     * Records one change of a node; the caller has checked the right already. Who acted, for whom and the audience come
     * from the call context ({@see DriveCallContextService}); a SHARED audience and the on-behalf principal are kept
     * in the change's context (the activity table).
     */
    public function recordChange(
        DriveNode $driveNode,
        string $eventType,
        ?int $driveFileVersionId = null,
        ?string $path = null,
        ?string $previousPath = null,
        ?string $workingCopyKey = null,
        ?string $onBehalfOfPrincipalKey = null,
        ?string $actorPrincipalKey = null
    ): DriveChangeEvent {
        $driveChangeEvent = DriveChangeEvent::newInstance();
        $driveChangeEvent->driveSpaceId = (int)$driveNode->driveSpaceId;
        $driveChangeEvent->driveNodeId = isset($driveNode->id) ? (int)$driveNode->id : null;
        $driveChangeEvent->eventType = $eventType;
        $driveChangeEvent->driveFileVersionId = $driveFileVersionId;
        $driveChangeEvent->path = $path !== null ? mb_substr($path, 0, 2000) : null;
        $driveChangeEvent->previousPath = $previousPath !== null ? mb_substr($previousPath, 0, 2000) : null;
        $driveChangeEvent->actorPrincipalKey = $actorPrincipalKey ?? $this->findActingPrincipalKeyOfCurrentCaller();
        $driveChangeEvent->workingCopyKey = $workingCopyKey;
        $driveChangeEvent = $this->storeSequencedEvent($driveChangeEvent);
        $this->getDriveActivityEventsService()->recordChangeContext(
            $driveChangeEvent,
            $onBehalfOfPrincipalKey ?? $this->findOnBehalfOfPrincipalKeyOfCurrentCaller(),
            $this->getDriveSpacesService()->getCurrentAudience()
        );
        return $driveChangeEvent;
    }

    /**
     * Records an event of a space that names no single node: TRANSFER_PREPARED, SPACE_ERASED (docs/api.md 3.3). An event of
     * an erased space keeps its row after the space's rows are gone (its sequence comes from `$changeSeq`, the space's
     * last sequence read before the erase).
     */
    public function recordSpaceEvent(int $driveSpaceId, string $eventType, DriveChangeEventPayload $driveChangeEventPayload, ?int $lastChangeSeqOfErasedSpace = null): DriveChangeEvent
    {
        $driveChangeEvent = DriveChangeEvent::newInstance();
        $driveChangeEvent->driveSpaceId = $driveSpaceId;
        $driveChangeEvent->driveNodeId = null;
        $driveChangeEvent->eventType = $eventType;
        $driveChangeEvent->actorPrincipalKey = $this->findActingPrincipalKeyOfCurrentCaller();
        $driveChangeEvent->payload = $driveChangeEventPayload;
        return $this->storeSequencedEvent($driveChangeEvent, $lastChangeSeqOfErasedSpace);
    }

    /**
     * Stores an event with its space sequence and its transaction id, inside the caller's transaction (or one of its
     * own): the sequence update locks the space row until the commit, so events of one space commit in sequence order.
     */
    protected function storeSequencedEvent(DriveChangeEvent $driveChangeEvent, ?int $lastChangeSeqOfErasedSpace = null): DriveChangeEvent
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService->runInCurrentOrNewTransaction($this->storeSequencedEventInTransaction(...), $driveChangeEvent, $lastChangeSeqOfErasedSpace);
    }

    /** {@see storeSequencedEvent()} inside the transaction */
    protected function storeSequencedEventInTransaction(DriveChangeEvent $driveChangeEvent, ?int $lastChangeSeqOfErasedSpace): DriveChangeEvent
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $spaceSeq = $connection->fetchOne(
            'UPDATE "' . DBDriveSpaceModel::getTableName() . '" SET "changeSeq" = "changeSeq" + 1 WHERE "id" = ? RETURNING "changeSeq"',
            [(int)$driveChangeEvent->driveSpaceId]
        );
        $driveChangeEvent->spaceSeq = $spaceSeq !== false ? (int)$spaceSeq : (int)$lastChangeSeqOfErasedSpace + 1;
        $driveChangeEvent->txid = (string)$connection->fetchOne('SELECT pg_current_xact_id()::text');
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveChangeEvent $storedEvent */
            $storedEvent = $driveChangeEvent->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $this->writeContentIndexTaskOfEvent($storedEvent);
        return $storedEvent;
    }

    /**
     * The content index's task the change owes, in the change's transaction (plan 14 › Tasks and jobs): nothing while
     * the tenant's index is off, the credential is READ_ONLY or the task table is missing.
     */
    protected function writeContentIndexTaskOfEvent(DriveChangeEvent $driveChangeEvent): void
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        $driveIndexTasksService->writeTaskForChangeEvent($driveChangeEvent);
    }

    /**
     * The principal that acts right now: the author of a new version, the creator of a node, the actor of a change and
     * of an access — the call context's `principalKey` (`system:<job>` for the service's own work).
     */
    public function findActingPrincipalKeyOfCurrentCaller(): ?string
    {
        return DriveCallContextService::instance()->getPrincipalKey();
    }

    /** The operator behind an agent (`onBehalfOfPrincipalKey` of the context), null when the caller acts for itself */
    public function findOnBehalfOfPrincipalKeyOfCurrentCaller(): ?string
    {
        return DriveCallContextService::instance()->getOnBehalfOfPrincipalKey();
    }

    /**
     * Records an event of the application on a node (e.g. `LINKED`, `UNLINKED`, `IMPORTED_TO_MEDIA_LIBRARY`): its own
     * type (upper case, digits and `_`, 2 to 64 characters, none of the drive's types), a short detail, who acted and
     * for whom (the actor defaults to the context's principal). It shows in the node's history among the changes. Kept in
     * the activity table: without it (code before schema) nothing is recorded and null is answered.
     *
     * @throws BadRequestException
     */
    public function recordHostEvent(DriveNode $driveNode, string $eventType, ?string $detail = null, ?string $actorPrincipalKey = null, ?string $onBehalfOfPrincipalKey = null): ?DriveActivityEvent
    {
        $actorPrincipalKey ??= $this->findActingPrincipalKeyOfCurrentCaller();
        return $this->getDriveActivityEventsService()->recordHostEvent($driveNode, $eventType, $detail, $actorPrincipalKey, $onBehalfOfPrincipalKey ?? $this->findOnBehalfOfPrincipalKeyOfCurrentCaller(), $this->getDriveSpacesService()->getCurrentAudience());
    }

    /**
     * A node's history, newest first: its changes, its accesses and the application's events, at most `$limit`.
     * `$eventTypes` keeps these types only; `$eventGroup` keeps `changes` (everything but accesses) or `accesses`
     * (VIEWED, DOWNLOADED, READ_BY_AGENT).
     *
     * @param string[]|null $eventTypes
     * @throws BadRequestException
     */
    public function buildNodeHistory(DriveNode $driveNode, int $limit = self::DEFAULT_NODE_HISTORY_LIMIT, ?array $eventTypes = null, ?string $eventGroup = null): DriveChangeEventListItems
    {
        if ($eventGroup !== null && !in_array($eventGroup, [DriveChangeEvent::EVENT_GROUP_CHANGES, DriveChangeEvent::EVENT_GROUP_ACCESSES], true)) {
            throw new BadRequestException(sprintf('eventGroup is %s or %s.', DriveChangeEvent::EVENT_GROUP_CHANGES, DriveChangeEvent::EVENT_GROUP_ACCESSES));
        }
        $limit = max(1, min(self::MAX_NODE_HISTORY_LIMIT, $limit));
        $driveChangeEvents = $this->findChangesOfNode($driveNode, $limit, $eventTypes, $eventGroup);
        $activityEventTypes = $eventTypes;
        if ($eventGroup === DriveChangeEvent::EVENT_GROUP_ACCESSES) {
            $activityEventTypes = array_values(array_intersect($eventTypes ?? DriveChangeEvent::ACCESS_EVENT_TYPES, DriveChangeEvent::ACCESS_EVENT_TYPES));
        }
        $driveActivityEvents = $this->getDriveActivityEventsService()->findActivityEventsOfNode($driveNode, $limit, $activityEventTypes);
        if ($eventGroup === DriveChangeEvent::EVENT_GROUP_CHANGES) {
            $keptActivityEvents = new DriveActivityEvents();
            foreach ($driveActivityEvents->getElements() as $driveActivityEvent) {
                if (!in_array($driveActivityEvent->eventType, DriveChangeEvent::ACCESS_EVENT_TYPES, true)) {
                    $keptActivityEvents->add($driveActivityEvent);
                }
            }
            $driveActivityEvents = $keptActivityEvents;
        }
        return $this->buildHistoryListItems($driveChangeEvents, $driveActivityEvents, $limit);
    }

    /**
     * The changes of a space after the cursor (a `spaceSeq`), in sequence order, at most `$limit`; changes the working
     * copy made itself are left out when its key is given.
     */
    public function findChangesSince(int $driveSpaceId, int $afterSpaceSeq, int $limit = self::MAX_CHANGES_PER_PAGE, ?string $excludedWorkingCopyKey = null): DriveChangeEvents
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.spaceSeq > :afterSpaceSeq")
            ->setParameter('driveSpaceId', $driveSpaceId)
            ->setParameter('afterSpaceSeq', $afterSpaceSeq)
            ->orderBy("{$alias}.spaceSeq", 'ASC')
            ->setMaxResults(max(1, min(self::MAX_CHANGES_PER_PAGE, $limit)));
        if ($excludedWorkingCopyKey !== null) {
            $queryBuilder->andWhere("({$alias}.workingCopyKey IS NULL OR {$alias}.workingCopyKey <> :excludedWorkingCopyKey)")
                ->setParameter('excludedWorkingCopyKey', $excludedWorkingCopyKey);
        }
        $driveChangeEvents = $repoClass->find($queryBuilder, false);
        return $driveChangeEvents instanceof DriveChangeEvents ? $driveChangeEvents : new DriveChangeEvents();
    }

    /**
     * The changes one working copy made in its space (its key on the change), newest first, at most `$limit`; only the
     * given event types when named (e.g. [DriveChangeEvent::EVENT_CREATED]: the nodes it created, to clean up the
     * traces of a throwaway working copy).
     *
     * @param string[]|null $eventTypes
     */
    public function findChangesOfWorkingCopy(DriveWorkingCopy $driveWorkingCopy, ?array $eventTypes = null, int $limit = self::MAX_CHANGES_PER_PAGE): DriveChangeEvents
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.workingCopyKey = :workingCopyKey")
            ->setParameter('driveSpaceId', (int)$driveWorkingCopy->driveSpaceId)
            ->setParameter('workingCopyKey', (string)$driveWorkingCopy->workingCopyKey)
            ->orderBy("{$alias}.id", 'DESC')
            ->setMaxResults(max(1, min(self::MAX_CHANGES_PER_PAGE, $limit)));
        if ($eventTypes !== null) {
            $eventTypes = array_values(array_unique(array_map('strval', $eventTypes)));
            if ($eventTypes === []) {
                return new DriveChangeEvents();
            }
            $queryBuilder->andWhere("{$alias}.eventType IN (:eventTypes)")->setParameter('eventTypes', $eventTypes);
        }
        $driveChangeEvents = $repoClass->find($queryBuilder, false);
        return $driveChangeEvents instanceof DriveChangeEvents ? $driveChangeEvents : new DriveChangeEvents();
    }

    /**
     * For whom each node was created (the on-behalf principal of its CREATED / COPIED_IN change), keyed by node id; nodes
     * created by a principal acting for itself, before the context was kept, or without the activity table are missing.
     * Two batched reads (the creation changes of the nodes, then their context).
     *
     * @param int[] $driveNodeIds
     * @return string[] node id => on-behalf principal key
     */
    public function findCreationOnBehalfOfPrincipalKeys(array $driveNodeIds): array
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds))));
        if ($driveNodeIds === []) {
            return [];
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveNodeId IN (:driveNodeIds)")
            ->andWhere("{$alias}.eventType IN (:creationEventTypes)")
            ->setParameter('driveNodeIds', $driveNodeIds)
            ->setParameter('creationEventTypes', [DriveChangeEvent::EVENT_CREATED, DriveChangeEvent::EVENT_COPIED_IN]);
        $driveChangeEvents = $repoClass->find($queryBuilder, false);
        if (!$driveChangeEvents instanceof DriveChangeEvents) {
            return [];
        }
        $driveNodeIdsByChangeEventId = [];
        foreach ($driveChangeEvents->getElements() as $driveChangeEvent) {
            $driveNodeIdsByChangeEventId[(int)$driveChangeEvent->id] = (int)$driveChangeEvent->driveNodeId;
        }
        $onBehalfOfPrincipalKeysByNodeId = [];
        foreach ($this->getDriveActivityEventsService()->findContextsOfChangeEvents(array_keys($driveNodeIdsByChangeEventId))->getElements() as $changeContext) {
            $driveNodeId = $driveNodeIdsByChangeEventId[(int)$changeContext->driveChangeEventId] ?? null;
            if ($driveNodeId !== null && ($changeContext->onBehalfOfPrincipalKey ?? null) !== null) {
                $onBehalfOfPrincipalKeysByNodeId[$driveNodeId] = (string)$changeContext->onBehalfOfPrincipalKey;
            }
        }
        return $onBehalfOfPrincipalKeysByNodeId;
    }

    /**
     * The newest changes of one node, newest first, under the caller's rights; only `$eventTypes` when given, only the
     * group's types with `$eventGroup` ({@see buildNodeHistory()}).
     *
     * @param string[]|null $eventTypes
     */
    public function findChangesOfNode(DriveNode $driveNode, int $limit = self::DEFAULT_NODE_HISTORY_LIMIT, ?array $eventTypes = null, ?string $eventGroup = null): DriveChangeEvents
    {
        if ($eventTypes === []) {
            return new DriveChangeEvents();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.driveNodeId = :driveNodeId")
            ->setParameter('driveSpaceId', (int)$driveNode->driveSpaceId)
            ->setParameter('driveNodeId', (int)$driveNode->id)
            ->orderBy("{$alias}.id", 'DESC')
            ->setMaxResults(max(1, min(self::MAX_NODE_HISTORY_LIMIT, $limit)));
        if ($eventTypes !== null) {
            $queryBuilder->andWhere("{$alias}.eventType IN (:eventTypes)")->setParameter('eventTypes', array_values($eventTypes));
        }
        if ($eventGroup === DriveChangeEvent::EVENT_GROUP_ACCESSES) {
            $queryBuilder->andWhere("{$alias}.eventType IN (:accessEventTypes)")->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES);
        } elseif ($eventGroup === DriveChangeEvent::EVENT_GROUP_CHANGES) {
            $queryBuilder->andWhere("{$alias}.eventType NOT IN (:accessEventTypes)")->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES);
        }
        $driveChangeEvents = $repoClass->find($queryBuilder, false);
        return $driveChangeEvents instanceof DriveChangeEvents ? $driveChangeEvents : new DriveChangeEvents();
    }

    /** The history entries of changes (with their context, when recorded) */
    public function buildChangeEventListItems(DriveChangeEvents $driveChangeEvents): DriveChangeEventListItems
    {
        return $this->buildHistoryListItems($driveChangeEvents, new DriveActivityEvents(), self::MAX_CHANGES_PER_PAGE);
    }

    /**
     * Changes and activities as one history, newest first, at most `$limit`; principal keys instead of names (the client
     * resolves names; for a SHARED audience it hides the staff).
     */
    protected function buildHistoryListItems(DriveChangeEvents $driveChangeEvents, DriveActivityEvents $driveActivityEvents, int $limit): DriveChangeEventListItems
    {
        $driveChangeEventIds = [];
        foreach ($driveChangeEvents->getElements() as $driveChangeEvent) {
            $driveChangeEventIds[] = (int)$driveChangeEvent->id;
        }
        $changeContextsByChangeEventId = [];
        foreach ($this->getDriveActivityEventsService()->findContextsOfChangeEvents($driveChangeEventIds)->getElements() as $changeContext) {
            $changeContextsByChangeEventId[(int)$changeContext->driveChangeEventId] = $changeContext;
        }
        $audience = $this->getDriveSpacesService()->getCurrentAudience();
        $historyListItems = [];
        foreach ($driveChangeEvents->getElements() as $driveChangeEvent) {
            $changeContext = $changeContextsByChangeEventId[(int)$driveChangeEvent->id] ?? null;
            $driveChangeEventListItem = new DriveChangeEventListItem();
            $driveChangeEventListItem->id = (int)$driveChangeEvent->id;
            $driveChangeEventListItem->eventSource = DriveChangeEventListItem::SOURCE_CHANGE;
            $driveChangeEventListItem->eventType = (string)$driveChangeEvent->eventType;
            $driveChangeEventListItem->occurredAt = $driveChangeEvent->getCreatedTime();
            $driveChangeEventListItem->actorPrincipalKey = $driveChangeEvent->actorPrincipalKey ?? null;
            $driveChangeEventListItem->onBehalfOfPrincipalKey = $changeContext?->onBehalfOfPrincipalKey ?? null;
            $driveChangeEventListItem->audience = $changeContext?->audience;
            $driveChangeEventListItem->path = $driveChangeEvent->path;
            $driveChangeEventListItem->previousPath = $driveChangeEvent->previousPath;
            $driveChangeEventListItem->driveFileVersionId = $driveChangeEvent->driveFileVersionId;
            $driveChangeEventListItem->isFromWorkingCopy = $driveChangeEvent->workingCopyKey !== null;
            $historyListItems[] = $driveChangeEventListItem;
        }
        foreach ($driveActivityEvents->getElements() as $driveActivityEvent) {
            $driveChangeEventListItem = new DriveChangeEventListItem();
            $driveChangeEventListItem->id = (int)$driveActivityEvent->id;
            $driveChangeEventListItem->eventSource = DriveChangeEventListItem::SOURCE_ACTIVITY;
            $driveChangeEventListItem->eventType = (string)$driveActivityEvent->eventType;
            $driveChangeEventListItem->occurredAt = $driveActivityEvent->getCreatedTime();
            $driveChangeEventListItem->actorPrincipalKey = $driveActivityEvent->actorPrincipalKey ?? null;
            $driveChangeEventListItem->onBehalfOfPrincipalKey = $driveActivityEvent->onBehalfOfPrincipalKey ?? null;
            $driveChangeEventListItem->audience = $driveActivityEvent->audience;
            $driveChangeEventListItem->contentVariant = $driveActivityEvent->contentVariant;
            $driveChangeEventListItem->detail = $driveActivityEvent->detail;
            // the client's IP is personal data of the person who accessed: staff only, never in a SHARED answer
            $driveChangeEventListItem->clientIp = $audience === DriveSpace::AUDIENCE_INTERNAL ? ($driveActivityEvent->clientIp ?? null) : null;
            $driveChangeEventListItem->driveFileVersionId = $driveActivityEvent->driveFileVersionId;
            $historyListItems[] = $driveChangeEventListItem;
        }
        usort($historyListItems, [$this, 'compareHistoryListItemsNewestFirst']);
        $driveChangeEventListItems = new DriveChangeEventListItems();
        foreach (array_slice($historyListItems, 0, max(1, $limit)) as $driveChangeEventListItem) {
            $driveChangeEventListItems->add($driveChangeEventListItem);
        }
        return $driveChangeEventListItems;
    }

    /** Newest first; at the same second, activities (an access, an application's event) after the change they follow */
    public function compareHistoryListItemsNewestFirst(DriveChangeEventListItem $firstListItem, DriveChangeEventListItem $secondListItem): int
    {
        $timeComparison = ($secondListItem->occurredAt?->getTimestamp() ?? 0) <=> ($firstListItem->occurredAt?->getTimestamp() ?? 0);
        if ($timeComparison !== 0) {
            return $timeComparison;
        }
        if ($firstListItem->eventSource !== $secondListItem->eventSource) {
            return $firstListItem->eventSource === DriveChangeEventListItem::SOURCE_ACTIVITY ? -1 : 1;
        }
        return $secondListItem->id <=> $firstListItem->id;
    }

    protected function getDriveActivityEventsService(): DriveActivityEventsService
    {
        /** @var DriveActivityEventsService $driveActivityEventsService */
        $driveActivityEventsService = DDDService::instance()->getService(DriveActivityEventsService::class);
        return $driveActivityEventsService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    /** The newest `spaceSeq` of a space (its `changeSeq`); 0 without changes (I4) */
    public function findNewestChangeId(int $driveSpaceId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "changeSeq" FROM "' . DBDriveSpaceModel::getTableName() . '" WHERE "id" = ?',
            [$driveSpaceId]
        );
    }

    /**
     * The `spaceSeq` a working copy's cursor stands for: the cursor itself while it lies within the space's sequence;
     * beyond it, the cursor is the id of a change event (up to 1.0.1 the working copy feed answered event ids as its
     * cursor) and stands for the `spaceSeq` of the newest event of the space up to that id (0 when there is none).
     */
    public function findSpaceSeqOfCursor(int $driveSpaceId, int $cursor): int
    {
        if ($cursor <= $this->findNewestChangeId($driveSpaceId)) {
            return $cursor;
        }
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COALESCE(MAX("spaceSeq"), 0) FROM "' . DBDriveChangeEventModel::getTableName() . '" WHERE "driveSpaceId" = ? AND "id" <= ?',
            [$driveSpaceId, $cursor]
        );
    }

    /**
     * The feed over every space (J1): events after the cursor `(txid, id)`, ordered by it, only of transactions below
     * the oldest transaction still running on the cluster (`pg_snapshot_xmin`), so nothing that commits later can fall
     * behind the cursor. Read on the primary. Access events are never in the change table's feed.
     */
    public function findFeedPage(?DriveFeedCursor $afterCursor, int $limit = self::MAX_CHANGES_PER_PAGE): DriveChangeEvents
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $feedBound = (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT pg_snapshot_xmin(pg_current_snapshot())::text');
        // accesses (VIEWED, DOWNLOADED) stay out of the feed; READ_BY_AGENT is a change event of the feed (docs/api.md 3.3)
        $queryBuilder->andWhere("{$alias}.txid < :feedBound")->setParameter('feedBound', $feedBound)
            ->andWhere("{$alias}.eventType NOT IN (:accessEventTypes)")->setParameter('accessEventTypes', [DriveChangeEvent::EVENT_VIEWED, DriveChangeEvent::EVENT_DOWNLOADED])
            ->orderBy("{$alias}.txid", 'ASC')->addOrderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, min(self::MAX_CHANGES_PER_PAGE, $limit)));
        if ($afterCursor !== null) {
            $queryBuilder->andWhere("({$alias}.txid > :afterTxid OR ({$alias}.txid = :afterTxid AND {$alias}.id > :afterId))")
                ->setParameter('afterTxid', $afterCursor->txid)
                ->setParameter('afterId', $afterCursor->id);
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveChangeEvents = $repoClass->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveChangeEvents instanceof DriveChangeEvents ? $driveChangeEvents : new DriveChangeEvents();
    }

    /**
     * Ids of access events (`DriveChangeEvent::ACCESS_EVENT_TYPES`, e.g. `READ_BY_AGENT`) in the change table created
     * before `$createdBefore`, oldest first; changes of other types are never selected.
     *
     * @return int[]
     */
    public function findAccessEventIdsCreatedBefore(DateTime $createdBefore, int $limit): array
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("{$alias}.id")
            ->andWhere("{$alias}.eventType IN (:accessEventTypes)")
            ->andWhere("{$alias}.created < :createdBefore")
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->setParameter('createdBefore', $createdBefore->format('Y-m-d H:i:s'))
            ->orderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        return array_values(array_map('intval', $queryBuilder->getQuery()->getSingleColumnResult()));
    }

    /**
     * The number of access events in the change table created before `$createdBefore` (a dry run of the retention).
     */
    public function countAccessEventsCreatedBefore(DateTime $createdBefore): int
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("COUNT({$alias}.id)")
            ->andWhere("{$alias}.eventType IN (:accessEventTypes)")
            ->andWhere("{$alias}.created < :createdBefore")
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->setParameter('createdBefore', $createdBefore->format('Y-m-d H:i:s'));
        return (int)$queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Deletes access events of the change table by id; an id of another event type is left alone.
     *
     * @param int[] $driveChangeEventIds
     * @return int rows deleted
     */
    public function deleteAccessEventsByIds(array $driveChangeEventIds): int
    {
        $driveChangeEventIds = array_values(array_unique(array_filter(array_map('intval', $driveChangeEventIds))));
        if ($driveChangeEventIds === []) {
            return 0;
        }
        return (int)DBDriveChangeEvent::createQueryBuilder()->delete(DBDriveChangeEvent::BASE_ORM_MODEL, 'changeEvent')
            ->where('changeEvent.id IN (:driveChangeEventIds)')
            ->andWhere('changeEvent.eventType IN (:accessEventTypes)')
            ->setParameter('driveChangeEventIds', $driveChangeEventIds)
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->getQuery()->execute();
    }
}

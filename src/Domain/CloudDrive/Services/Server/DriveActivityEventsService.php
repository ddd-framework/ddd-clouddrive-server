<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\DDDBundle;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvent;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvents;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Activities\DBDriveActivityEvent;
use DDD\Domain\CloudDrive\Repo\DB\Server\Activities\DBDriveActivityEvents;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * The activity of files beside their changes ({@see DriveActivityEvent}): accesses (`VIEWED`, `DOWNLOADED`), host
 * events, and the context of a change (on behalf of whom, as which audience). The activity table is part of the
 * service's schema: an access that cannot be recorded fails the call (a missing table or column is an error of the
 * deployment, never a reason to leave an access unrecorded).
 *
 * @method DriveActivityEvent|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBDriveActivityEvent getEntityRepoClassInstance()
 * @method DBDriveActivityEvents getEntitySetRepoClassInstance()
 */
class DriveActivityEventsService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveActivityEvent::class;

    /** @var string A host event type: upper case, digits and underscores, 2 to 64 characters */
    public const string HOST_EVENT_TYPE_PATTERN = '/^[A-Z][A-Z0-9_]{1,63}$/';

    /** @var int Default of `CloudDrive.Server.settings.accessEventDedupSeconds` */
    public const int DEFAULT_ACCESS_EVENT_DEDUP_SECONDS = 600;

    /**
     * Records that a person opened a preview (INLINE: `VIEWED`) or downloaded the original (DOWNLOAD: `DOWNLOADED`) of
     * a file; a thumbnail is no access. The same actor, file, version and type within `accessEventDedupSeconds` is
     * recorded once. Answers the recorded event, null when nothing was recorded.
     */
    public function recordContentAccess(DriveNode $driveNode, DriveContentGrant $driveContentGrant, string $audience, ?string $onBehalfOfPrincipalKey = null): ?DriveActivityEvent
    {
        $eventType = match ($driveContentGrant->purpose) {
            DriveContentGrant::PURPOSE_INLINE, DriveContentGrant::PURPOSE_RENDITION => DriveChangeEvent::EVENT_VIEWED,
            DriveContentGrant::PURPOSE_DOWNLOAD => DriveChangeEvent::EVENT_DOWNLOADED,
            default => null,
        };
        if ($eventType === null) {
            return null;
        }
        $actorPrincipalKey = $this->findActingPrincipalKey();
        if ($this->hasRecentAccess($driveNode, $driveContentGrant->driveFileVersionId, $eventType, $actorPrincipalKey)) {
            return null;
        }
        $driveActivityEvent = $this->buildActivityEvent($driveNode, $eventType, $actorPrincipalKey, $onBehalfOfPrincipalKey, $audience);
        $driveActivityEvent->driveFileVersionId = $driveContentGrant->driveFileVersionId;
        $driveActivityEvent->contentVariant = $driveContentGrant->purpose;
        $driveActivityEvent->clientIp = $this->findClientIpOfCurrentRequest();
        return $this->storeActivityEvent($driveActivityEvent);
    }

    /**
     * Records an event of the application ({@see DriveChangesService::recordHostEvent()}).
     *
     * @throws BadRequestException a type that is no host type (pattern, or a type of the drive itself)
     */
    public function recordHostEvent(DriveNode $driveNode, string $eventType, ?string $detail, ?string $actorPrincipalKey, ?string $onBehalfOfPrincipalKey, string $audience): ?DriveActivityEvent
    {
        if (preg_match(static::HOST_EVENT_TYPE_PATTERN, $eventType) !== 1 || in_array($eventType, DriveChangeEvent::DRIVE_EVENT_TYPES, true)) {
            throw new BadRequestException(sprintf('"%s" is no host event type (upper case, digits and _, 2 to 64 characters, none of the drive\'s own types).', $eventType));
        }
        $driveActivityEvent = $this->buildActivityEvent($driveNode, $eventType, $actorPrincipalKey, $onBehalfOfPrincipalKey, $audience);
        $driveActivityEvent->detail = $detail !== null && trim($detail) !== '' ? mb_substr(trim($detail), 0, 500) : null;
        return $this->storeActivityEvent($driveActivityEvent);
    }

    /** Records who a change's actor acted for and as which audience (only when there is something to record) */
    public function recordChangeContext(DriveChangeEvent $driveChangeEvent, ?string $onBehalfOfPrincipalKey, string $audience): ?DriveActivityEvent
    {
        if ($onBehalfOfPrincipalKey === null && $audience === DriveSpace::AUDIENCE_INTERNAL) {
            return null;
        }
        if (!isset($driveChangeEvent->id)) {
            return null;
        }
        $driveActivityEvent = DriveActivityEvent::newInstance();
        $driveActivityEvent->driveSpaceId = (int)$driveChangeEvent->driveSpaceId;
        $driveActivityEvent->driveNodeId = $driveChangeEvent->driveNodeId;
        $driveActivityEvent->driveChangeEventId = (int)$driveChangeEvent->id;
        $driveActivityEvent->eventType = (string)$driveChangeEvent->eventType;
        $driveActivityEvent->driveFileVersionId = $driveChangeEvent->driveFileVersionId;
        $driveActivityEvent->actorPrincipalKey = $driveChangeEvent->actorPrincipalKey;
        $driveActivityEvent->onBehalfOfPrincipalKey = $onBehalfOfPrincipalKey;
        $driveActivityEvent->audience = $audience;
        return $this->storeActivityEvent($driveActivityEvent);
    }

    /**
     * The newest accesses and host events of a node, newest first (without the context rows of changes).
     *
     * @param string[]|null $eventTypes only these types
     */
    public function findActivityEventsOfNode(DriveNode $driveNode, int $limit, ?array $eventTypes = null): DriveActivityEvents
    {
        if ($eventTypes === []) {
            return new DriveActivityEvents();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.driveNodeId = :driveNodeId")
            ->andWhere("{$alias}.driveChangeEventId IS NULL")
            ->setParameter('driveSpaceId', (int)$driveNode->driveSpaceId)
            ->setParameter('driveNodeId', (int)$driveNode->id)
            ->orderBy("{$alias}.id", 'DESC')
            ->setMaxResults(max(1, min(DriveChangesService::MAX_NODE_HISTORY_LIMIT, $limit)));
        if ($eventTypes !== null) {
            $queryBuilder->andWhere("{$alias}.eventType IN (:eventTypes)")->setParameter('eventTypes', array_values($eventTypes));
        }
        $driveActivityEvents = $repoClass->find($queryBuilder, false);
        return $driveActivityEvents instanceof DriveActivityEvents ? $driveActivityEvents : new DriveActivityEvents();
    }

    /**
     * The context rows of changes, by change id.
     *
     * @param int[] $driveChangeEventIds
     */
    public function findContextsOfChangeEvents(array $driveChangeEventIds): DriveActivityEvents
    {
        $driveChangeEventIds = array_values(array_unique(array_filter(array_map('intval', $driveChangeEventIds))));
        if ($driveChangeEventIds === []) {
            return new DriveActivityEvents();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveChangeEventId IN (:driveChangeEventIds)")->setParameter('driveChangeEventIds', $driveChangeEventIds);
        $driveActivityEvents = $repoClass->find($queryBuilder, false);
        return $driveActivityEvents instanceof DriveActivityEvents ? $driveActivityEvents : new DriveActivityEvents();
    }

    /** Deletes the activity of a space (the erase of a space) */
    public function deleteActivityOfSpace(int $driveSpaceId): void
    {
        DBDriveActivityEvent::createQueryBuilder()->delete(DBDriveActivityEvent::BASE_ORM_MODEL, 'activity')
            ->where('activity.driveSpaceId = :driveSpaceId')->setParameter('driveSpaceId', $driveSpaceId)->getQuery()->execute();
    }

    /**
     * Ids of accesses (`DriveChangeEvent::ACCESS_EVENT_TYPES`) of the activity table created before `$createdBefore`,
     * oldest first; context rows of changes and host events are never selected.
     *
     * @return int[]
     */
    public function findAccessEventIdsCreatedBefore(DateTime $createdBefore, int $limit): array
    {
        $queryBuilder = DBDriveActivityEvent::createQueryBuilder(true);
        $alias = DBDriveActivityEvent::getBaseModelAlias();
        $queryBuilder->select("{$alias}.id")
            ->andWhere("{$alias}.eventType IN (:accessEventTypes)")
            ->andWhere("{$alias}.driveChangeEventId IS NULL")
            ->andWhere("{$alias}.created < :createdBefore")
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->setParameter('createdBefore', $createdBefore->format('Y-m-d H:i:s'))
            ->orderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        return array_values(array_map('intval', $queryBuilder->getQuery()->getSingleColumnResult()));
    }

    /** The number of accesses of the activity table created before `$createdBefore` */
    public function countAccessEventsCreatedBefore(DateTime $createdBefore): int
    {
        $queryBuilder = DBDriveActivityEvent::createQueryBuilder(true);
        $alias = DBDriveActivityEvent::getBaseModelAlias();
        $queryBuilder->select("COUNT({$alias}.id)")
            ->andWhere("{$alias}.eventType IN (:accessEventTypes)")
            ->andWhere("{$alias}.driveChangeEventId IS NULL")
            ->andWhere("{$alias}.created < :createdBefore")
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->setParameter('createdBefore', $createdBefore->format('Y-m-d H:i:s'));
        return (int)$queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Deletes accesses of the activity table by id; a context row or host event with one of the ids is left alone.
     *
     * @param int[] $driveActivityEventIds
     * @return int rows deleted
     */
    public function deleteAccessEventsByIds(array $driveActivityEventIds): int
    {
        $driveActivityEventIds = array_values(array_unique(array_filter(array_map('intval', $driveActivityEventIds))));
        if ($driveActivityEventIds === []) {
            return 0;
        }
        return (int)DBDriveActivityEvent::createQueryBuilder()->delete(DBDriveActivityEvent::BASE_ORM_MODEL, 'activity')
            ->where('activity.id IN (:driveActivityEventIds)')
            ->andWhere('activity.eventType IN (:accessEventTypes)')
            ->andWhere('activity.driveChangeEventId IS NULL')
            ->setParameter('driveActivityEventIds', $driveActivityEventIds)
            ->setParameter('accessEventTypes', DriveChangeEvent::ACCESS_EVENT_TYPES)
            ->getQuery()->execute();
    }

    /**
     * Deletes the context rows of the given changes (their changes were deleted).
     *
     * @param int[] $driveChangeEventIds
     * @return int rows deleted
     */
    public function deleteContextsOfChangeEvents(array $driveChangeEventIds): int
    {
        $driveChangeEventIds = array_values(array_unique(array_filter(array_map('intval', $driveChangeEventIds))));
        if ($driveChangeEventIds === []) {
            return 0;
        }
        return (int)DBDriveActivityEvent::createQueryBuilder()->delete(DBDriveActivityEvent::BASE_ORM_MODEL, 'activity')
            ->where('activity.driveChangeEventId IN (:driveChangeEventIds)')
            ->setParameter('driveChangeEventIds', $driveChangeEventIds)
            ->getQuery()->execute();
    }

    /**
     * The public IP of the current request's client: Symfony's `Request::getClientIp()`, which honours the host's
     * trusted proxies (a forwarding header counts only from a trusted proxy; never read raw); null without a request
     * (console, worker) or for a value that is no IP.
     */
    public function findClientIpOfCurrentRequest(): ?string
    {
        try {
            $requestStack = DDDBundle::getContainer()->get('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE);
            $clientIp = $requestStack instanceof RequestStack ? $requestStack->getCurrentRequest()?->getClientIp() : null;
        } catch (Throwable) {
            return null;
        }
        return is_string($clientIp) && filter_var($clientIp, FILTER_VALIDATE_IP) !== false ? substr($clientIp, 0, 45) : null;
    }

    protected function hasRecentAccess(DriveNode $driveNode, ?int $driveFileVersionId, string $eventType, ?string $actorPrincipalKey): bool
    {
        $dedupSeconds = DriveServerSettings::get('settings.accessEventDedupSeconds');
        $dedupSeconds = is_numeric($dedupSeconds) ? (int)$dedupSeconds : static::DEFAULT_ACCESS_EVENT_DEDUP_SECONDS;
        if ($dedupSeconds <= 0) {
            return false;
        }
        $queryBuilder = DBDriveActivityEvent::createQueryBuilder(true);
        $alias = DBDriveActivityEvent::getBaseModelAlias();
        $queryBuilder->select("COUNT({$alias}.id)")
            ->andWhere("{$alias}.driveNodeId = :driveNodeId")
            ->andWhere("{$alias}.eventType = :eventType")
            ->andWhere("{$alias}.created >= :since")
            ->setParameter('driveNodeId', (int)$driveNode->id)
            ->setParameter('eventType', $eventType)
            ->setParameter('since', DateTime::fromTimestamp(time() - $dedupSeconds)->format('Y-m-d H:i:s'));
        $queryBuilder->andWhere($driveFileVersionId !== null ? "{$alias}.driveFileVersionId = :driveFileVersionId" : "{$alias}.driveFileVersionId IS NULL");
        if ($driveFileVersionId !== null) {
            $queryBuilder->setParameter('driveFileVersionId', $driveFileVersionId);
        }
        $queryBuilder->andWhere($actorPrincipalKey !== null ? "{$alias}.actorPrincipalKey = :actorPrincipalKey" : "{$alias}.actorPrincipalKey IS NULL");
        if ($actorPrincipalKey !== null) {
            $queryBuilder->setParameter('actorPrincipalKey', $actorPrincipalKey);
        }
        return (int)$queryBuilder->getQuery()->getSingleScalarResult() > 0;
    }

    protected function buildActivityEvent(DriveNode $driveNode, string $eventType, ?string $actorPrincipalKey, ?string $onBehalfOfPrincipalKey, string $audience): DriveActivityEvent
    {
        $driveActivityEvent = DriveActivityEvent::newInstance();
        $driveActivityEvent->driveSpaceId = (int)$driveNode->driveSpaceId;
        $driveActivityEvent->driveNodeId = isset($driveNode->id) ? (int)$driveNode->id : null;
        $driveActivityEvent->eventType = $eventType;
        $driveActivityEvent->actorPrincipalKey = $actorPrincipalKey;
        $driveActivityEvent->onBehalfOfPrincipalKey = $onBehalfOfPrincipalKey;
        $driveActivityEvent->audience = $audience;
        return $driveActivityEvent;
    }

    /**
     * Writes the event; a database error reaches the caller.
     *
     * @throws InternalErrorException the event was not written (`insert()` answers null without a resolvable service)
     */
    protected function storeActivityEvent(DriveActivityEvent $driveActivityEvent): DriveActivityEvent
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveActivityEvent|null $storedActivityEvent */
            $storedActivityEvent = $driveActivityEvent->insert();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if ($storedActivityEvent === null || !isset($storedActivityEvent->id)) {
            throw new InternalErrorException('The activity event ' . $driveActivityEvent->eventType . ' was not written.');
        }
        return $storedActivityEvent;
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
}

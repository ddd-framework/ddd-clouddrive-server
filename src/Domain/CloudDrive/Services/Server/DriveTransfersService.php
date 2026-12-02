<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfer;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfers;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Services\DDDService;

/**
 * The records of the two-step transfers (docs/api.md H2-H4): QUEUED → PREPARED → FINALIZED, or FAILED.
 * The logic lives in {@see DriveSpaceTransfersService}; this service reads and writes the rows.
 *
 * @method DriveTransfer find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveTransfers findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveTransfersService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveTransfer::class;

    /** A transfer by id, read fresh (rights are the caller's: the source or target space must be readable) */
    public function findTransfer(int $driveTransferId): ?DriveTransfer
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveTransfer = $this->find($driveTransferId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveTransfer instanceof DriveTransfer ? $driveTransfer : null;
    }

    public function storeTransfer(DriveTransfer $driveTransfer): DriveTransfer
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveTransfer $storedTransfer */
            $storedTransfer = $driveTransfer->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $storedTransfer;
    }

    /** Transfers PREPARED for longer than `$minutes` (the status warning) */
    public function findTransfersPreparedLongerThan(int $minutes, int $limit = 100): DriveTransfers
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.state = :state")->setParameter('state', DriveTransfer::STATE_PREPARED)
            ->andWhere("{$alias}.preparedAt < :preparedBefore")->setParameter('preparedBefore', DateTime::fromTimestamp(time() - $minutes * 60))
            ->orderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveTransfers = $repoClass->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveTransfers instanceof DriveTransfers ? $driveTransfers : new DriveTransfers();
    }
}

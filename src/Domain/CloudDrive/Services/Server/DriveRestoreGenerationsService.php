<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveFeedCursor;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGeneration;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGenerations;
use DDD\Domain\CloudDrive\Repo\DB\Server\Feed\DBDriveRestoreGenerationModel;
use DDD\Modules\CloudDriveServer\Exceptions\DriveCursorEpochConflictException;

/**
 * The epoch of the feed (docs/api.md J1, 3.4): `"<system identifier>.<restore generation>"`. The system identifier
 * changes when the database moves to another cluster (a dump restored elsewhere), the restore generation when the
 * operator starts one after a restore in place (`app:drive:feed:new-epoch`). J1 answers it with every page and refuses
 * a cursor of another epoch, and a cursor whose transaction lies beyond the database's next one (the database was set
 * back), with 409 `CURSOR_FROM_OTHER_EPOCH`: the host starts its feed over instead of waiting silently.
 *
 * @method DriveRestoreGeneration|null find(int|string|null $entityId, bool $useEntityRegistryCache = true)
 * @method DriveRestoreGenerations findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveRestoreGenerationsService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveRestoreGeneration::class;

    public function getCurrentEpoch(): string
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $systemIdentifier = (string)$connection->fetchOne('SELECT system_identifier::text FROM pg_control_system()');
        return $systemIdentifier . '.' . $this->getCurrentRestoreGeneration();
    }

    public function getCurrentRestoreGeneration(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COALESCE(MAX("restoreGeneration"), 0) FROM "' . DBDriveRestoreGenerationModel::getTableName() . '"'
        );
    }

    /** Starts the next restore generation (after a restore in place); every earlier feed cursor is refused from now on */
    public function startNewRestoreGeneration(string $reason): DriveRestoreGeneration
    {
        $driveRestoreGeneration = DriveRestoreGeneration::newInstance();
        $driveRestoreGeneration->restoreGeneration = $this->getCurrentRestoreGeneration() + 1;
        $driveRestoreGeneration->reason = mb_substr($reason, 0, 255);
        $driveRestoreGeneration->insert();
        return $driveRestoreGeneration;
    }

    /**
     * Refuses a cursor of another epoch (when the caller names its epoch) and one beyond the database's next
     * transaction
     *
     * @throws DriveCursorEpochConflictException
     */
    public function requireCursorOfCurrentEpoch(?DriveFeedCursor $driveFeedCursor, ?string $callerEpoch): void
    {
        $currentEpoch = $this->getCurrentEpoch();
        if ($callerEpoch !== null && $callerEpoch !== '' && $callerEpoch !== $currentEpoch) {
            throw DriveCursorEpochConflictException::ofEpoch($currentEpoch, 'The cursor belongs to another epoch of the drive database (a restore or another cluster): start the feed over.');
        }
        if ($driveFeedCursor === null) {
            return;
        }
        // compared in the database: a txid is a 64-bit number (xid8)
        $isBeyond = (bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT CAST(? AS xid8) >= pg_snapshot_xmax(pg_current_snapshot())',
            [$driveFeedCursor->txid]
        );
        if ($isBeyond) {
            throw DriveCursorEpochConflictException::ofEpoch($currentEpoch, 'The cursor lies beyond the database\'s newest transaction (the database was set back): start the feed over.');
        }
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveFeedCursor;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGeneration;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGenerations;
use DDD\Domain\CloudDrive\Repo\DB\Server\Feed\DBDriveRestoreGenerationModel;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveCursorEpochConflictException;
use Doctrine\DBAL\Exception\DriverException;

/**
 * The epoch of the feed (docs/api.md J1, 3.4): `"<system identifier>.<timeline>.<restore generation>"`.
 * - The system identifier changes when the database moves to another cluster (a dump restored elsewhere).
 * - The timeline changes when a replica is promoted (failover) or a point-in-time recovery ends: both keep the system
 *   identifier, and the transactions the old primary had committed but the new one never saw are lost, their xids
 *   handed out again. Without the timeline a host's cursor would pass over those new events unnoticed. It is the
 *   timeline of the WAL the database writes now (`pg_walfile_name(pg_current_wal_insert_lsn())`), not the one of the
 *   last checkpoint (`pg_control_checkpoint()`), which after a promotion lags until the first checkpoint on the new
 *   timeline. Both functions are executable by PUBLIC in a stock PostgreSQL; a provider that revoked them makes every
 *   feed call fail with a message naming the GRANT (never an epoch without the timeline). They fail on a standby: the
 *   service runs on the primary.
 * - The restore generation changes when the operator starts one after a restore in place (`app:drive:feed:new-epoch`)
 *   or an import starts one.
 * J1 answers the epoch with every page and refuses a cursor of another epoch, and a cursor whose transaction lies
 * beyond the database's next one (the database was set back), with 409 `CURSOR_FROM_OTHER_EPOCH`: the host starts its
 * feed over instead of waiting silently or skipping events.
 *
 * @method DriveRestoreGeneration|null find(int|string|null $entityId, bool $useEntityRegistryCache = true)
 * @method DriveRestoreGenerations findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveRestoreGenerationsService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveRestoreGeneration::class;

    /** PostgreSQL's SQLSTATE for a refused privilege */
    public const string SQLSTATE_INSUFFICIENT_PRIVILEGE = '42501';

    public function getCurrentEpoch(): string
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        try {
            $clusterRow = $connection->fetchAssociative(
                'SELECT (SELECT system_identifier::text FROM pg_control_system()) AS "systemIdentifier", pg_walfile_name(pg_current_wal_insert_lsn()) AS "walFileName"'
            );
        } catch (DriverException $driverException) {
            // only a refused privilege (42501) gets the hint; an unreachable database stays what it is (503)
            if ($driverException->getSQLState() !== static::SQLSTATE_INSUFFICIENT_PRIVILEGE) {
                throw $driverException;
            }
            throw new InternalErrorException(
                'The feed epoch needs pg_control_system(), pg_current_wal_insert_lsn() and pg_walfile_name(pg_lsn) on the primary '
                . '(PUBLIC may execute them in a stock PostgreSQL; where a provider revoked them: GRANT EXECUTE ON FUNCTION … TO <the service\'s role>): '
                . $driverException->getMessage()
            );
        }
        return static::buildEpoch(
            (string)($clusterRow['systemIdentifier'] ?? ''),
            static::parseTimelineOfWalFileName((string)($clusterRow['walFileName'] ?? '')),
            $this->getCurrentRestoreGeneration()
        );
    }

    public static function buildEpoch(string $systemIdentifier, int $timelineId, int $restoreGeneration): string
    {
        return $systemIdentifier . '.' . $timelineId . '.' . $restoreGeneration;
    }

    /**
     * The timeline of a WAL file name (`TTTTTTTTXXXXXXXXYYYYYYYY`, 24 hex digits: the first eight are the timeline)
     *
     * @throws InternalErrorException
     */
    public static function parseTimelineOfWalFileName(string $walFileName): int
    {
        if (preg_match('/^[0-9A-F]{24}$/i', $walFileName) !== 1) {
            throw new InternalErrorException(sprintf('The database answered no WAL file name for the feed epoch (%s).', $walFileName === '' ? 'empty' : $walFileName));
        }
        return (int)hexdec(substr($walFileName, 0, 8));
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
        // a count, never a boolean: drivers and poolers answer a boolean as true, 1, '1' or 't' ('f' cast to bool is true)
        $isBeyond = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT CASE WHEN CAST(? AS xid8) >= pg_snapshot_xmax(pg_current_snapshot()) THEN 1 ELSE 0 END',
            [$driveFeedCursor->txid]
        ) === 1;
        if ($isBeyond) {
            throw DriveCursorEpochConflictException::ofEpoch($currentEpoch, 'The cursor lies beyond the database\'s newest transaction (the database was set back): start the feed over.');
        }
    }
}

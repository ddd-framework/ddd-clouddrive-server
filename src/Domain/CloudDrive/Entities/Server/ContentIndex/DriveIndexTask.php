<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTask;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Work the content index owes (plan 14 › Tasks and jobs): one row per space, node and scope while work is owed, written
 * in the transaction of the change ({@see DriveIndexTasksService::writeTaskForChangeEvent()}), deleted by the
 * `drive_index` job when the index matches PostgreSQL again. No foreign key to nodes or spaces: a purge deletes those
 * in the same transaction. `driveNodeId` 0 is the space itself.
 *
 * A job takes the most urgent waiting task, not only the one it was sent for ({@see DriveIndexTasksService::claimNextTask()}):
 * higher `priority` first (a person's change {@see PRIORITY_CHANGE} before a backfill {@see PRIORITY_BACKFILL}; the
 * meaning vectors of a file's passages, scope {@see SCOPE_CONTENT}, {@see CONTENT_PRIORITY_OFFSET} below the task that
 * owed them), then the task waiting longest. A database without the column (code before schema) runs every task in the
 * order of its jobs, as before.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'driveNodeId', 'scope'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'updated'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'priority', 'updated'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveIndexTask::class)]
class DriveIndexTask extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveIndexTasksService::class;

    /** One node: a file, or a folder (its files below follow as tasks of their own) */
    public const string SCOPE_NODE = 'NODE';

    /** A whole space: erased (its points deleted) or to be indexed again */
    public const string SCOPE_SPACE = 'SPACE';

    /**
     * The meaning vectors (dense) of a file's passages that its `NODE` task left owed (`contentIndex.factsFirst`): the
     * `NODE` task writes the file's facts and every passage by its words at once, this task adds the vectors in slices
     */
    public const string SCOPE_CONTENT = 'CONTENT';

    public const array SCOPES = [self::SCOPE_NODE, self::SCOPE_SPACE, self::SCOPE_CONTENT];

    /** A change a person or a host made (upload, version, rename, move, description, trash) */
    public const int PRIORITY_CHANGE = 20;

    /** Nodes an operator names (`app:drive:index:reindex`): ahead of every change */
    public const int PRIORITY_OPERATOR = 40;

    /** Work the operator or the service asked for over many files (reconcile, a space indexed again, fill-missing-vectors) */
    public const int PRIORITY_BACKFILL = 0;

    /** A `CONTENT` task runs this far below the task that owed it: a changed file's passages before a backfill's facts */
    public const int CONTENT_PRIORITY_OFFSET = 15;

    public const string STATE_PENDING = 'PENDING';

    public const string STATE_RUNNING = 'RUNNING';

    public const string STATE_FAILED = 'FAILED';

    public const array STATES = [self::STATE_PENDING, self::STATE_RUNNING, self::STATE_FAILED];

    /**
     * Reason codes of a FAILED task whose cause lay outside the file (the search service or the embedder did not
     * answer, the collection was missing): `app:drive:maintain` puts such a task back after `heal.retryPauseHours`, at
     * most `heal.maxRetries` times ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService::retryFailedTasksOfOutsideCauses()})
     */
    public const array OUTSIDE_FAILURE_REASON_CODES = [
        DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE,
        DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE,
        DriveContentIndexUnavailableException::REASON_NOT_PROVISIONED,
        DriveContentIndexUnavailableException::REASON_NOT_CONFIGURED,
    ];

    /**
     * Causes outside the file that pass by themselves (the search service or the embedder not answering): the task is
     * put back with a short back-off ({@see TRANSIENT_RETRY_DELAYS_SECONDS}), no attempt counted, never FAILED for them
     */
    public const array TRANSIENT_REASON_CODES = [
        DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE,
        DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE,
    ];

    /**
     * Seconds until a task put back for a transient cause runs again, by its number of put-backs in a row (the last
     * value for every further one): within about a minute of the cause passing every owed task has run again
     */
    public const array TRANSIENT_RETRY_DELAYS_SECONDS = [15, 30, 60];

    /** Marks the put-backs of a transient cause in {@see $lastErrorCode} (`EMBEDDER_UNAVAILABLE (deferred 3)`) */
    public const string DEFERRAL_MARKER = 'deferred ';

    /** The final reason of a task the maintenance retried `heal.maxRetries` times without success (put before the last error) */
    public const string REASON_RETRIES_EXHAUSTED = 'RETRIES_EXHAUSTED';

    /** The reason of a task whose own work threw (`FAILED: <class>`): the file, or a fault of the service; final */
    public const string REASON_FAILED = 'FAILED';

    /** The code of a FAILED task without a recorded error */
    public const string REASON_UNKNOWN = 'UNKNOWN';

    /** Marks the retries of the maintenance in {@see $lastErrorCode} (`EMBEDDER_UNAVAILABLE (maintenance retry 2)`) */
    public const string MAINTENANCE_RETRY_MARKER = 'maintenance retry ';

    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveSpaceId = null;

    /** @var int|null The node; 0 for a space task */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveNodeId = 0;

    #[NotNull]
    #[Choice(choices: self::SCOPES)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $scope = self::SCOPE_NODE;

    #[NotNull]
    #[Choice(choices: self::STATES)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $state = self::STATE_PENDING;

    /** @var int|null Raised by every change; a job deletes the row only when it is the count it started with */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $changeCount = 1;

    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $attempts = 0;

    /**
     * @var int|null Higher first ({@see PRIORITY_CHANGE}, {@see PRIORITY_BACKFILL}); a raise keeps the higher value. A
     * row written before the column existed has 0 (a backfill)
     */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $priority = self::PRIORITY_BACKFILL;

    /**
     * @var string|null Why the last attempt failed (a short code and message); a retry of the maintenance is kept as
     *     ` (maintenance retry <n>)` behind it, a task it gave up on starts with {@see REASON_RETRIES_EXHAUSTED}
     */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $lastErrorCode = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->id ?? ($this->driveSpaceId . ':' . $this->driveNodeId . ':' . $this->scope));
    }
}

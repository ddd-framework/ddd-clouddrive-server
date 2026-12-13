<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTask;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Work the content index owes (plan 14 › Tasks and jobs): one row per space, node and scope while work is owed, written
 * in the transaction of the change ({@see DriveIndexTasksService::writeTaskForChangeEvent()}), deleted by the
 * `drive_index` job when the index matches PostgreSQL again. No foreign key to nodes or spaces: a purge deletes those
 * in the same transaction. `driveNodeId` 0 is the space itself.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'driveNodeId', 'scope'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'updated'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveIndexTask::class)]
class DriveIndexTask extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveIndexTasksService::class;

    /** One node: a file, or a folder (its files below follow as tasks of their own) */
    public const string SCOPE_NODE = 'NODE';

    /** A whole space: erased (its points deleted) or to be indexed again */
    public const string SCOPE_SPACE = 'SPACE';

    public const array SCOPES = [self::SCOPE_NODE, self::SCOPE_SPACE];

    public const string STATE_PENDING = 'PENDING';

    public const string STATE_RUNNING = 'RUNNING';

    public const string STATE_FAILED = 'FAILED';

    public const array STATES = [self::STATE_PENDING, self::STATE_RUNNING, self::STATE_FAILED];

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

    /** @var string|null Why the last attempt failed (a short code and message) */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $lastErrorCode = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->id ?? ($this->driveSpaceId . ':' . $this->driveNodeId . ':' . $this->scope));
    }
}

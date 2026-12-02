<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Transfers;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Transfers\DBDriveTransfer;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A transfer of nodes between two spaces in two steps (docs/api.md H): step 1 writes the target and locks
 * the source (PREPARED, with the id mapping); step 2 (finalize) purges the source. QUEUED while an asynchronous step 1
 * waits for its worker; FAILED when it could not run.
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveTransfer::class)]
class DriveTransfer extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveTransfersService::class;

    public const string STATE_QUEUED = 'QUEUED';
    public const string STATE_PREPARED = 'PREPARED';
    public const string STATE_FINALIZED = 'FINALIZED';
    public const string STATE_FAILED = 'FAILED';
    public const array STATES = [self::STATE_QUEUED, self::STATE_PREPARED, self::STATE_FINALIZED, self::STATE_FAILED];

    #[NotNull]
    public ?int $sourceDriveSpaceId = null;

    #[NotNull]
    public ?int $targetDriveSpaceId = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $targetFolderNodeId = null;

    /** @var string|null The source nodes the caller named, a JSON list of ids ({@see getDriveNodeIds()}) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    public ?string $driveNodeIdsJson = null;

    #[NotNull]
    #[Choice(choices: self::STATES)]
    #[Length(max: 16)]
    public ?string $state = self::STATE_QUEUED;

    /** @var string|null JSON of the step-1 result: transferred nodes (source → target), counts and skips */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $resultJson = null;

    /** @var string|null Who asked (principal key); the job runs with the rights checked at enqueue (docs/api.md 4.7) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $principalKey = null;

    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $onBehalfOfPrincipalKey = null;

    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $audience = null;

    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $failureReason = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $preparedAt = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $finalizedAt = null;

    /** @return int[] */
    public function getDriveNodeIds(): array
    {
        $driveNodeIds = json_decode((string)($this->driveNodeIdsJson ?? '[]'), true);
        return is_array($driveNodeIds) ? array_values(array_map('intval', $driveNodeIds)) : [];
    }

    /** @param int[] $driveNodeIds */
    public function setDriveNodeIds(array $driveNodeIds): void
    {
        $this->driveNodeIdsJson = json_encode(array_values(array_map('intval', $driveNodeIds)), JSON_THROW_ON_ERROR);
    }
}

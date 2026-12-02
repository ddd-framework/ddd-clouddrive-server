<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Operations;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Operations\DBDriveOperation;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The record of one mutating call under its operation key (docs/api.md 4.2): unique per host deployment (`hostId`
 * = the context's `iss`), bound to the request hash. RUNNING holds a lease; DONE keeps the status and the result ids
 * (never entity images) for 7 days, so a retry rebuilds the answer from the current state of those ids.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['hostId', 'operationKey'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveOperation::class)]
class DriveOperation extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveOperationsService::class;

    public const string STATE_RUNNING = 'RUNNING';
    public const string STATE_DONE = 'DONE';

    #[NotNull]
    #[Length(max: 128)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $operationKey = null;

    /** @var string The host deployment (`iss` of the context) */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $hostId = null;

    /** @var string SHA-256 (hex) of method, path, canonical body, principal and mode */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $requestHash = null;

    #[NotNull]
    #[Choice(choices: [self::STATE_RUNNING, self::STATE_DONE])]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $state = self::STATE_RUNNING;

    /** @var string|null The holder of the lease: complete and release only with it; a takeover sets a new one */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $leaseToken = null;

    /** @var DateTime|null A RUNNING record belongs to its process until this moment */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $leaseExpiresAt = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $responseStatus = null;

    /** @var string|null The result kind the answer is rebuilt by (DriveOperationResult::KIND_*) */
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $resultKind = null;

    /** @var string|null JSON: ids and per-item results, never entity images */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $resultIds = null;

    /** @var DateTime|null The maintenance deletes the record after this */
    public ?DateTime $expiresAt = null;

    public function isDone(): bool
    {
        return $this->state === self::STATE_DONE;
    }
}

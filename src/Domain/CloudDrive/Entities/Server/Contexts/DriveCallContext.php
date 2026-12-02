<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Contexts;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Contexts\DBDriveCallContext;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A registered call context (docs/api.md 1.3, A1): a context whose header line reaches 6 KiB is posted once and then
 * named by its id; shared by every replica through the database. Valid until the JWS's `exp`, bound to its SHA-256.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['contextId'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['jwsSha256'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveCallContext::class)]
class DriveCallContext extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveCallContextsService::class;

    /** @var string The opaque id the call sends as `X-Drive-Context-Id` */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contextId = null;

    /** @var string SHA-256 (hex) of the JWS */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $jwsSha256 = null;

    /** @var string The JWS itself (verified again on every use) */
    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $jws = null;

    /** @var DateTime The context's `exp` */
    #[NotNull]
    public ?DateTime $expiresAt = null;
}

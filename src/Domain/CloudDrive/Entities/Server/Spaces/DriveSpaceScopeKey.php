<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKey;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceScopeKeysService;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * One scope key of a space (docs/api.md 3.1): the host sets the keys of a space (SYSTEM, K1 / K3); a USER
 * context holds grants on keys (`worldFiles:45`, a key ending in `:*` matches by prefix) and reaches the spaces that
 * carry a matching key.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'scopeKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['scopeKey'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveSpaceScopeKey::class)]
class DriveSpaceScopeKey extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveSpaceScopeKeysService::class;

    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveSpaceId = null;

    /** @var string The key, e.g. `worldFiles:45`, `agentDrive:account:7`, `library` */
    #[NotNull]
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $scopeKey = null;
}

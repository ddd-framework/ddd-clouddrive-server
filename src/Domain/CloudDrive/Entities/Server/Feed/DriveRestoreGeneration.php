<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Feed;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Feed\DBDriveRestoreGeneration;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * One restore generation of the service's database (docs/api.md 3.4): after the database was restored from a backup,
 * the operator starts a new one (`app:drive:feed:new-epoch`), so every cursor of the feed from before is refused with
 * 409 `CURSOR_FROM_OTHER_EPOCH` instead of silently showing nothing. The feed's epoch is the cluster's system
 * identifier, the WAL timeline and the highest generation; no row = generation 0.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['restoreGeneration'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveRestoreGeneration::class)]
class DriveRestoreGeneration extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveRestoreGenerationsService::class;

    /** @var int|null The generation, counted up from 1 */
    #[NotNull]
    public ?int $restoreGeneration = null;

    /** @var string|null Why the operator started it (e.g. "restored to 2026-12-01 10:00 UTC") */
    #[Length(max: 255)]
    public ?string $reason = null;
}

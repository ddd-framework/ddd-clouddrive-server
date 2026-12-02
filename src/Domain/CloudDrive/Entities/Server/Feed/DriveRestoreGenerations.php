<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Feed;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Feed\DBDriveRestoreGenerations;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;

/**
 * @property DriveRestoreGeneration[] $elements
 * @method DriveRestoreGeneration[] getElements()
 * @method DriveRestoreGeneration|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveRestoreGenerations::class)]
class DriveRestoreGenerations extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveRestoreGenerationsService::class;
}

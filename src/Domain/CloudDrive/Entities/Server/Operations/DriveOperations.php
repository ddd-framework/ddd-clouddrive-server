<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Operations;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Operations\DBDriveOperations;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;

/**
 * @property DriveOperation[] $elements
 * @method DriveOperation[] getElements()
 * @method DriveOperation|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveOperations::class)]
class DriveOperations extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveOperationsService::class;
}

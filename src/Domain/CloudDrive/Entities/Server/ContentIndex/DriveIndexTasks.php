<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTasks;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;

/**
 * @property DriveIndexTask[] $elements
 * @method DriveIndexTask[] getElements()
 * @method DriveIndexTask|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveIndexTasks::class)]
class DriveIndexTasks extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveIndexTasksService::class;
}

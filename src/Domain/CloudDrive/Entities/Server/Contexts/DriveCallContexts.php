<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Contexts;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Contexts\DBDriveCallContexts;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextsService;

/**
 * @property DriveCallContext[] $elements
 * @method DriveCallContext[] getElements()
 * @method DriveCallContext|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveCallContexts::class)]
class DriveCallContexts extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveCallContextsService::class;
}

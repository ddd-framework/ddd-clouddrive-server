<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKeys;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceScopeKeysService;

/**
 * @property DriveSpaceScopeKey[] $elements
 * @method DriveSpaceScopeKey[] getElements()
 * @method DriveSpaceScopeKey|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveSpaceScopeKeys::class)]
class DriveSpaceScopeKeys extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveSpaceScopeKeysService::class;
}

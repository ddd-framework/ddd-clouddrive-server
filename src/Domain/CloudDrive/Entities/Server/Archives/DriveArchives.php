<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Archives\DBDriveArchives;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;

/**
 * @property DriveArchive[] $elements
 * @method DriveArchive[] getElements()
 * @method DriveArchive|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveArchives::class)]
class DriveArchives extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveArchivesService::class;
}

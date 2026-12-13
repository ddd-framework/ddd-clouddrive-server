<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTasks;

/**
 * @method DriveIndexTasks find(DoctrineQueryBuilder $queryBuilder = null, $useEntityRegistrCache = true)
 */
class DBDriveIndexTasks extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveIndexTask::class;
    public const string BASE_ENTITY_SET_CLASS = DriveIndexTasks::class;
}

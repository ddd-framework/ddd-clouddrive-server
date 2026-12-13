<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveIndexTask extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveIndexTask::class;
    public const string BASE_ORM_MODEL = DBDriveIndexTaskModel::class;
}

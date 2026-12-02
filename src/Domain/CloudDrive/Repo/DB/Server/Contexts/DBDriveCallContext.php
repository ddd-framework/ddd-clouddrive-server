<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Contexts;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallContext;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveCallContext extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveCallContext::class;
    public const string BASE_ORM_MODEL = DBDriveCallContextModel::class;
}

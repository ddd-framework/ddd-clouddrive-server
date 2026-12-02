<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Operations;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperation;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveOperation extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveOperation::class;
    public const string BASE_ORM_MODEL = DBDriveOperationModel::class;
}

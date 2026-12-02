<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Spaces;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpaceScopeKey;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveSpaceScopeKey extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveSpaceScopeKey::class;
    public const string BASE_ORM_MODEL = DBDriveSpaceScopeKeyModel::class;
}

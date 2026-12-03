<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Archives;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchive;

/**
 * Service-internal table: no space rights apply (the archive service checks host and principal).
 */
class DBDriveArchive extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveArchive::class;
    public const string BASE_ORM_MODEL = DBDriveArchiveModel::class;
}

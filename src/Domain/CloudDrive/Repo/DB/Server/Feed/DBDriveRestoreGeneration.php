<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Feed;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGeneration;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveRestoreGeneration extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveRestoreGeneration::class;
    public const string BASE_ORM_MODEL = DBDriveRestoreGenerationModel::class;
}

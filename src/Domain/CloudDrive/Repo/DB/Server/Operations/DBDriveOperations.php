<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Operations;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperations;

class DBDriveOperations extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveOperation::class;
    public const string BASE_ENTITY_SET_CLASS = DriveOperations::class;
}

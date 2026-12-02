<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Spaces;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpaceScopeKeys;

class DBDriveSpaceScopeKeys extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveSpaceScopeKey::class;
    public const string BASE_ENTITY_SET_CLASS = DriveSpaceScopeKeys::class;
}

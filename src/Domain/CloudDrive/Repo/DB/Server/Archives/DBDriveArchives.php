<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Archives;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchives;

class DBDriveArchives extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveArchive::class;
    public const string BASE_ENTITY_SET_CLASS = DriveArchives::class;
}

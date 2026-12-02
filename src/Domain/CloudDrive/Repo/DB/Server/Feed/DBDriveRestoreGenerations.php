<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Feed;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGenerations;

class DBDriveRestoreGenerations extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveRestoreGeneration::class;
    public const string BASE_ENTITY_SET_CLASS = DriveRestoreGenerations::class;
}

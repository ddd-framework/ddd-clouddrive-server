<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Contexts;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallContexts;

class DBDriveCallContexts extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveCallContext::class;
    public const string BASE_ENTITY_SET_CLASS = DriveCallContexts::class;
}

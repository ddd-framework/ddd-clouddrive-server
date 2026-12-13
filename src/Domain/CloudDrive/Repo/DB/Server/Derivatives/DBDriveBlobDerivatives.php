<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivatives;

class DBDriveBlobDerivatives extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveBlobDerivative::class;
    public const string BASE_ENTITY_SET_CLASS = DriveBlobDerivatives::class;
}

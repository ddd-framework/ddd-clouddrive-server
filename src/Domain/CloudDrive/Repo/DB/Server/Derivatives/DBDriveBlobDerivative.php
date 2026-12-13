<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;

/**
 * Service-internal table: no space rights apply (the derivatives belong to blobs; every read path checks the file's
 * rights before it serves one).
 */
class DBDriveBlobDerivative extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveBlobDerivative::class;
    public const string BASE_ORM_MODEL = DBDriveBlobDerivativeModel::class;
}

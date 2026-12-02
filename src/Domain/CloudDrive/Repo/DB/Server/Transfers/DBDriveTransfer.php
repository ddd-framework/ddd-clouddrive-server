<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Transfers;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfer;

/**
 * Service-internal table: no space rights apply (only the service's own code reaches it).
 */
class DBDriveTransfer extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveTransfer::class;
    public const string BASE_ORM_MODEL = DBDriveTransferModel::class;
}

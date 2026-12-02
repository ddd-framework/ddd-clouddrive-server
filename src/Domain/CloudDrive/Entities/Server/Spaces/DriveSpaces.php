<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces as ClientDriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaces;

/**
 * The server's binding of {@see ClientDriveSpaces} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveSpaces::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveSpaces::class)]
class DriveSpaces extends ClientDriveSpaces
{
}

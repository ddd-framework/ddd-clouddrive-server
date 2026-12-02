<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Activities;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvents as ClientDriveActivityEvents;
use DDD\Domain\CloudDrive\Services\Server\DriveActivityEventsService;
use DDD\Domain\CloudDrive\Repo\DB\Server\Activities\DBDriveActivityEvents;

/**
 * The server's binding of {@see ClientDriveActivityEvents} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveActivityEvents::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveActivityEvents::class)]
class DriveActivityEvents extends ClientDriveActivityEvents
{
    /** The client names a service it does not ship; without one, `insert()` writes nothing and returns null */
    public const string SERVICE_NAME = DriveActivityEventsService::class;
}

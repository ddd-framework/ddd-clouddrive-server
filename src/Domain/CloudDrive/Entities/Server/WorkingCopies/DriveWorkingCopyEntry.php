<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry as ClientDriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntry;

/**
 * The server's binding of {@see ClientDriveWorkingCopyEntry} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveWorkingCopyEntry::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveWorkingCopyId', 'path'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'driveNodeId'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveWorkingCopyEntry::class)]
class DriveWorkingCopyEntry extends ClientDriveWorkingCopyEntry
{
    use DriveServerEntityTrait;

}

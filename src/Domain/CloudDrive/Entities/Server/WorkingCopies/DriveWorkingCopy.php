<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy as ClientDriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopy;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The server's binding of {@see ClientDriveWorkingCopy} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveWorkingCopy::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'workingCopyKey'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveWorkingCopy::class)]
class DriveWorkingCopy extends ClientDriveWorkingCopy
{
    use DriveServerEntityTrait;

    /** @var bool A pull of the space's changes is asked for (a column instead of a cache mark) */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isPullRequested = false;

    /** @var DateTime|null When the pull was asked for */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $pullRequestedAt = null;
}

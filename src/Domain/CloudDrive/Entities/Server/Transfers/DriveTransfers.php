<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Transfers;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Transfers\DBDriveTransfers;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;

/**
 * @property DriveTransfer[] $elements
 * @method DriveTransfer[] getElements()
 * @method DriveTransfer|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveTransfers::class)]
class DriveTransfers extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveTransfersService::class;
}

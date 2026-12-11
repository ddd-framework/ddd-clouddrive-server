<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;

/** The control store with lease prune batches of four (several batches over a few rows) */
class SmallBatchDriveControlStoreService extends DriveControlStoreService
{
    public const int LEASE_PRUNE_BATCH_SIZE = 4;
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Cache\Cache;

/** The maintenance with its ingest dispatch locks on a given cache, the lock step reachable from a test */
class LockCacheDriveMaintenanceService extends DriveMaintenanceService
{
    public function __construct(public Cache $ingestDispatchLockCache)
    {
    }

    protected function getIngestDispatchLockCache(): Cache
    {
        return $this->ingestDispatchLockCache;
    }

    public function acquireIngestDispatchLockOfVersion(int $driveFileVersionId): string|false|null
    {
        return $this->acquireIngestDispatchLock($driveFileVersionId, 60);
    }
}

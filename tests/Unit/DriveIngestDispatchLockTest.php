<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Tests\CloudDriveServer\Support\LockCacheDriveMaintenanceService;
use DDD\Tests\CloudDriveServer\Support\ScriptedLockTestCache;
use PHPUnit\Framework\TestCase;

/**
 * The dispatch lock of the maintenance's ingests: a version dispatched within the lock's lifetime is left out, but a
 * cache that refuses every lock never makes a version look queued (its blob would wait for ever)
 */
class DriveIngestDispatchLockTest extends TestCase
{
    public function testAVersionDispatchedWithinTheLockIsLeftOut(): void
    {
        $scriptedLockTestCache = new ScriptedLockTestCache();
        $driveMaintenanceService = new LockCacheDriveMaintenanceService($scriptedLockTestCache);
        $lockToken = $driveMaintenanceService->acquireIngestDispatchLockOfVersion(7);
        $this->assertIsString($lockToken);
        $this->assertFalse($driveMaintenanceService->acquireIngestDispatchLockOfVersion(7), 'already queued');
        $this->assertIsString($driveMaintenanceService->acquireIngestDispatchLockOfVersion(8), 'another version');
        $this->assertSame(
            [DriveMaintenanceService::INGEST_DISPATCH_LOCK_PREFIX . '7', DriveMaintenanceService::INGEST_DISPATCH_LOCK_PREFIX . '8'],
            array_keys($scriptedLockTestCache->heldLockTokens),
            'the probe lock is released'
        );
    }

    public function testACacheRefusingEveryLockDispatchesEveryTime(): void
    {
        $driveMaintenanceService = new LockCacheDriveMaintenanceService(new ScriptedLockTestCache(isRefusingEveryLock: true));
        $this->assertNull($driveMaintenanceService->acquireIngestDispatchLockOfVersion(7), 'no lock: dispatch anyway');
        $this->assertNull($driveMaintenanceService->acquireIngestDispatchLockOfVersion(7));
    }
}

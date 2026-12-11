<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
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

    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
        parent::tearDown();
    }

    public function testWithoutAnActiveScopeTheKeyIsUnchanged(): void
    {
        EntityManagerFactory::setActiveScope(null);
        $this->assertSame('clouddrive.maintain.ingest-dispatched.7', DriveMaintenanceService::buildIngestDispatchLockKey(7));
    }

    public function testTwoScopesGiveDistinctKeysWithoutReservedCharacters(): void
    {
        EntityManagerFactory::setActiveScope('TENANT_A');
        $tenantAKey = DriveMaintenanceService::buildIngestDispatchLockKey(7);
        EntityManagerFactory::setActiveScope('TENANT_B');
        $tenantBKey = DriveMaintenanceService::buildIngestDispatchLockKey(7);
        EntityManagerFactory::setActiveScope('TENANT_B', 'g2');
        $tenantBGenerationTwoKey = DriveMaintenanceService::buildIngestDispatchLockKey(7);
        $this->assertCount(3, array_unique([$tenantAKey, $tenantBKey, $tenantBGenerationTwoKey]));
        foreach ([$tenantAKey, $tenantBKey, $tenantBGenerationTwoKey] as $scopedKey) {
            $this->assertMatchesRegularExpression('/^clouddrive\.maintain\.ingest-dispatched\.[0-9a-f]{16}_7$/', $scopedKey);
        }
        $scriptedLockTestCache = new ScriptedLockTestCache();
        $driveMaintenanceService = new LockCacheDriveMaintenanceService($scriptedLockTestCache);
        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertIsString($driveMaintenanceService->acquireIngestDispatchLockOfVersion(7));
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertIsString($driveMaintenanceService->acquireIngestDispatchLockOfVersion(7), 'the same version id of another tenant is not held');
    }
}

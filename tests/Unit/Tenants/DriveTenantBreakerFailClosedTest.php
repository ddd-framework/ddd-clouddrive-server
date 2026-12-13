<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Tests\CloudDriveServer\Support\UnreadableStoreDriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Tests\CloudDriveServer\Support\InMemoryLockingCache;
use DDD\Tests\CloudDriveServer\Support\SharedCacheDriveControlStoreService;
use PHPUnit\Framework\TestCase;
use Throwable;

/** A breaker nobody can read is open (review finding: an unreadable store manufactured a closed breaker) */
class DriveTenantBreakerFailClosedTest extends TestCase
{
    public function testAnUnreadableStoreReadsAsOpen(): void
    {
        $this->assertTrue((new UnreadableStoreDriveTenantBreakerService())->findState('tenant-a')->isOpen);
    }

    public function testAnUnreadableStoreNamesItsReadFailureWithoutHostsOrCredentials(): void
    {
        $driveTenantBreakerState = (new UnreadableStoreDriveTenantBreakerService())->findState('tenant-a');
        $this->assertTrue($driveTenantBreakerState->isOpen);
        $this->assertTrue($driveTenantBreakerState->isUnread());
        $this->assertNotNull($driveTenantBreakerState->unreadReason);
        $this->assertFalse(DriveTenantBreakerState::createClosed('tenant-a', time())->isUnread());
        $described = DriveTenantBreakerService::describeReadFailure(new \RuntimeException(
            'SQLSTATE[08006] [7] connection to server at "db-7.tenants.example.com" (10.42.0.7), port 5432 failed: timeout expired host=db-7.tenants.example.com user=drive password=s3cret'
        ));
        $this->assertStringStartsWith('RuntimeException: SQLSTATE[08006] [7] connection to server at', $described);
        $this->assertStringContainsString('failed: timeout expired', $described);
        foreach (['db-7', '10.42.0.7', 'example.com', 'drive password', 's3cret'] as $secret) {
            $this->assertStringNotContainsString($secret, $described);
        }
    }

    public function testTheLastStateReadIsServedUpToTheStaleServingBoundThenOpen(): void
    {
        $unreadableStoreDriveTenantBreakerService = new UnreadableStoreDriveTenantBreakerService();
        $staleServingSeconds = $unreadableStoreDriveTenantBreakerService->getStaleServingSeconds();
        $this->assertSame(DriveTenantBreakerService::DEFAULT_STALE_SERVING_SECONDS, $staleServingSeconds);
        $unreadableStoreDriveTenantBreakerService->rememberStateReadEarlier(DriveTenantBreakerState::createClosed('tenant-a', time() - $staleServingSeconds + 10));
        $this->assertFalse($unreadableStoreDriveTenantBreakerService->findState('tenant-a')->isOpen, 'within the bound: the last state read (plan 3.3.16)');
        $unreadableStoreDriveTenantBreakerService->rememberStateReadEarlier(DriveTenantBreakerState::createClosed('tenant-a', time() - $staleServingSeconds - 1));
        $this->assertTrue($unreadableStoreDriveTenantBreakerService->findState('tenant-a')->isOpen, 'past the bound: fail closed');
    }

    public function testAFailedReadIsRememberedSoRequestsDoNotEachWaitForTheStore(): void
    {
        // review finding: while serving stale, every request first waited for the store's statement timeout
        $unreadableStoreDriveTenantBreakerService = new UnreadableStoreDriveTenantBreakerService();
        $unreadableStoreDriveTenantBreakerService->rememberStateReadEarlier(DriveTenantBreakerState::createClosed('tenant-a', time() - 60));
        $unreadableStoreDriveTenantBreakerService->rememberStateReadEarlier(DriveTenantBreakerState::createClosed('tenant-b', time() - 60));
        foreach (['tenant-a', 'tenant-b', 'tenant-a'] as $tenantId) {
            $this->assertFalse($unreadableStoreDriveTenantBreakerService->findState($tenantId)->isOpen, 'served stale');
        }
        $this->assertSame(1, $unreadableStoreDriveTenantBreakerService->unreadableDriveControlStoreService->breakerReadCount, 'one read waited, the others answered from the memo');
    }

    public function testAfterTheMemoRanOutOneRequestAsksTheStoreAndTheOthersAnswerFromTheMemo(): void
    {
        // review finding: every request in the seconds after the memo ran out waited for the statement timeout again;
        // three workers of one pool share a cache that holds locks (as Redis or APCu), whatever this machine has
        $sharedCache = new InMemoryLockingCache();
        $askingDriveControlStoreService = new SharedCacheDriveControlStoreService($sharedCache);
        $otherWorkerDriveControlStoreService = new SharedCacheDriveControlStoreService($sharedCache);
        $thirdWorkerDriveControlStoreService = new SharedCacheDriveControlStoreService($sharedCache);
        // a failure some seconds ago, its memo run out, the store still in recovery (the pool's cache)
        $sharedCache->set(DriveControlStoreService::READ_RECOVERY_KEY, time() + DriveControlStoreService::READ_RECOVERY_SECONDS, DriveControlStoreService::READ_RECOVERY_SECONDS);
        $this->assertTrue($askingDriveControlStoreService->beginStoreRead(), 'one request asks the store');
        $this->assertFalse($otherWorkerDriveControlStoreService->beginStoreRead(), 'another worker meanwhile answers from the memo');
        $this->assertFalse($thirdWorkerDriveControlStoreService->beginStoreRead(), 'and a third');
        $askingDriveControlStoreService->noteStoreReadSucceeded();
        $this->assertTrue($otherWorkerDriveControlStoreService->beginStoreRead(), 'the store answered: everyone asks it again');
        $this->assertTrue($thirdWorkerDriveControlStoreService->beginStoreRead(), 'no single flight once recovered');
    }

    public function testTheOpenTenantsOfAnUnreadableStoreAreNoEmptyList(): void
    {
        $this->expectException(Throwable::class);
        (new UnreadableStoreDriveTenantBreakerService())->findOpenTenantIds();
    }
}

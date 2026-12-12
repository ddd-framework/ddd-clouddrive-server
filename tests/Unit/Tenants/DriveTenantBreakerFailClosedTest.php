<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Tests\CloudDriveServer\Support\UnreadableStoreDriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use PHPUnit\Framework\TestCase;
use Throwable;

/** A breaker nobody can read is open (review finding: an unreadable store manufactured a closed breaker) */
class DriveTenantBreakerFailClosedTest extends TestCase
{
    public function testAnUnreadableStoreReadsAsOpen(): void
    {
        $this->assertTrue((new UnreadableStoreDriveTenantBreakerService())->findState('tenant-a')->isOpen);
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

    public function testTheOpenTenantsOfAnUnreadableStoreAreNoEmptyList(): void
    {
        $this->expectException(Throwable::class);
        (new UnreadableStoreDriveTenantBreakerService())->findOpenTenantIds();
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Tests\CloudDriveServer\Support\UnreadableStoreDriveTenantBreakerService;
use PHPUnit\Framework\TestCase;
use Throwable;

/** A breaker nobody can read is open (review finding: an unreadable store manufactured a closed breaker) */
class DriveTenantBreakerFailClosedTest extends TestCase
{
    public function testAnUnreadableStoreReadsAsOpen(): void
    {
        $this->assertTrue((new UnreadableStoreDriveTenantBreakerService())->findState('tenant-a')->isOpen);
    }

    public function testTheOpenTenantsOfAnUnreadableStoreAreNoEmptyList(): void
    {
        $this->expectException(Throwable::class);
        (new UnreadableStoreDriveTenantBreakerService())->findOpenTenantIds();
    }
}

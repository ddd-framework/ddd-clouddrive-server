<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueSelector;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueState;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueStates;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/** Fairness of the job queue (plan §7.1 F-D1…F-D4): reserved first, burst capped, reserved shares of others kept */
class DriveTenantQueueSelectorTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        // drive_ingest: 3 live consumers; a and b reserve 1 each, c reserves none, burst 2 each
        foreach (['tenant-a' => 1, 'tenant-b' => 1, 'tenant-c' => 0] as $tenantId => $reserved) {
            $this->tenantFileFixture->addTenant($tenantId);
            $this->tenantFileFixture->entriesById[$tenantId]['shares']['drive_ingest'] = ['reserved' => $reserved, 'burst' => 2];
        }
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
    }

    public function testFloodingTenantNeverTakesTheReservedConsumersOfOthers(): void
    {
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());
        $states = new DriveTenantQueueStates();
        $states->add(new DriveTenantQueueState('tenant-c', 5, 0, 100, 1, true));
        $states->add(new DriveTenantQueueState('tenant-a', 1, 0, 50, 0, true));
        $states->add(new DriveTenantQueueState('tenant-b', 1, 0, 70, 0, true));

        // 1 of 3 consumers busy (c): a and b below reserved come first; c's burst would leave 0 free for 2 unused reserved
        $this->assertSame(['tenant-a', 'tenant-b'], DriveTenantQueueSelector::orderTenantsToAsk($registry, $states, 'drive_ingest', 1000, [], 3));
    }

    public function testBurstTenantIsAskedWhenOthersHaveNoWorkAndNeverAboveItsBurst(): void
    {
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());
        $states = new DriveTenantQueueStates();
        $states->add(new DriveTenantQueueState('tenant-a', 0, 9223372036, 0, 0, true));
        $states->add(new DriveTenantQueueState('tenant-b', 0, 9223372036, 0, 0, true));
        $states->add(new DriveTenantQueueState('tenant-c', 3, 0, 0, 0, true));
        $this->assertSame(['tenant-c'], DriveTenantQueueSelector::orderTenantsToAsk($registry, $states, 'drive_ingest', 1000, [], 3));

        $states->add(new DriveTenantQueueState('tenant-c', 3, 0, 0, 2, true));
        $this->assertSame([], DriveTenantQueueSelector::orderTenantsToAsk($registry, $states, 'drive_ingest', 1000, [], 3), 'never above its burst');
    }

    public function testOpenBreakerAndFutureRowsAreNotAsked(): void
    {
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());
        $states = new DriveTenantQueueStates();
        $states->add(new DriveTenantQueueState('tenant-a', 1, 2000, 0, 0, true));
        $this->assertSame(['tenant-b'], DriveTenantQueueSelector::orderTenantsToAsk($registry, $states, 'drive_ingest', 1000, ['tenant-c'], 3));
    }
}

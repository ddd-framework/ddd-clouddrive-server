<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Tests\CloudDriveServer\Support\DeadlineTestDriveTenantsProbe;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantControlStoreTestTrait;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The breaker (plan §3.3.1b, review findings): authoritative in the control store (a lost mirror never closes it),
 * closed only by the prober's probe, backoff on failed probes, a probe that hangs is killed at its deadline.
 */
class TenantBreakerTest extends ServerApiTestCase
{
    use TenantControlStoreTestTrait;

    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->installTenantControlStore(['tenant-a', 'tenant-b']);
        $this->tenantFileFixture->addTenant('tenant-a', static::buildTestDatabaseValues());
        $this->tenantFileFixture->addTenant('tenant-b', static::buildTestDatabaseValues('localhost'));
        $this->tenantFileFixture->installMultiTenantProcess();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        $this->uninstallTenantControlStore();
        parent::tearDown();
    }

    public function testThreeFailuresOpenItAndOnlyAProbeClosesIt(): void
    {
        $tenantA = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $driveTenantBreakerService = new DriveTenantBreakerService();
        $driveTenantBreakerService->recordFailure($tenantA);
        $driveTenantBreakerService->recordFailure($tenantA);
        $this->assertFalse($driveTenantBreakerService->isOpen($tenantA));
        $driveTenantBreakerService->recordFailure($tenantA);

        // another pod, no mirror: the store says open
        $otherPodBreakerService = new DriveTenantBreakerService();
        $state = $otherPodBreakerService->findState('tenant-a');
        $this->assertTrue($state->isOpen, 'a lost mirror never closes the breaker');
        $this->assertFalse($state->isProbeDue(time()), 'the first probe waits its backoff');
        $this->assertSame(['tenant-a'], $otherPodBreakerService->findOpenTenantIds());

        // more failures while open: still open, the backoff unchanged
        $otherPodBreakerService->recordFailure($tenantA);
        $this->assertSame($state->probeDueAt, (new DriveTenantBreakerService())->findState('tenant-a')->probeDueAt);

        // a failed probe doubles the backoff, a successful one closes
        $afterFailedProbe = $otherPodBreakerService->recordProbe($tenantA, false);
        $this->assertTrue($afterFailedProbe->isOpen);
        $this->assertGreaterThan((int)$state->probeDueAt, (int)$afterFailedProbe->probeDueAt);
        $this->assertSame(2, $afterFailedProbe->openCount);
        $this->assertFalse($otherPodBreakerService->recordProbe($tenantA, true)->isOpen);
        $this->assertFalse((new DriveTenantBreakerService())->isOpen($tenantA));
    }

    public function testAHangingProbeIsKilledAtItsDeadlineAndCounts(): void
    {
        $driveTenantsProbe = new DeadlineTestDriveTenantsProbe();
        $driveTenantsProbe->hangingTenantIds = ['tenant-a'];
        $output = new BufferedOutput();
        $startedAt = microtime(true);
        for ($round = 0; $round < 3; $round++) {
            $driveTenantsProbe->runRound(8, $output);
        }
        $this->assertLessThan(10, microtime(true) - $startedAt, 'each hanging probe ends at its deadline');
        $this->assertStringContainsString('tenant tenant-a: deadline', $output->fetch());
        $this->assertTrue((new DriveTenantBreakerService())->findState('tenant-a')->isOpen, 'three killed probes open the breaker');
        $this->assertFalse((new DriveTenantBreakerService())->findState('tenant-b')->isOpen);

        // open and not due: the next round does not probe it
        $driveTenantsProbe->runRound(8, $output);
        $this->assertStringNotContainsString('tenant-a', $output->fetch());
    }
}

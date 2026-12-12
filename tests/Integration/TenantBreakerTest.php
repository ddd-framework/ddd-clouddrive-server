<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Tests\CloudDriveServer\Support\DeadlineTestDriveTenantsProbe;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantControlStoreTestTrait;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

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
        $this->tenantFileFixture->addTenant('tenant-b', static::buildTestDatabaseValues('127.0.0.1', 'tenant-b'));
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
        $driveTenantsProbe->runRound(8, $output);
        $this->assertLessThan(10, microtime(true) - $startedAt, 'a hanging probe ends at its deadline');
        $this->assertStringContainsString('tenant tenant-a: deadline', $output->fetch());
        $this->assertTrue((new DriveTenantBreakerService())->findState('tenant-a')->isOpen, 'one killed probe opens the breaker (rounds never reach the call threshold in its window)');
        $this->assertFalse((new DriveTenantBreakerService())->findState('tenant-b')->isOpen);

        // open and not due: the next round does not probe it
        $driveTenantsProbe->runRound(8, $output);
        $this->assertStringNotContainsString('tenant-a', $output->fetch());
    }

    public function testAFailureOfAServedTenantsResourcesCountsTowardsItsBreaker(): void
    {
        // review finding: a secret mismatch after the enter ended 503 without being counted
        $driveTenantContextService = DriveTenantContextService::instance();
        $tenantA = $driveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $driveRequestSubscriber = new DriveRequestSubscriber();
        $kernel = $this->createMock(HttpKernelInterface::class);
        for ($failure = 0; $failure < DriveTenantBreakerService::FAILURE_THRESHOLD; $failure++) {
            $driveTenantContextService->enterTenant($tenantA);
            $exceptionEvent = new ExceptionEvent($kernel, Request::create('/api/drive/nodes'), HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('wrapped', 0, DriveTenantUnavailableException::forCaller()));
            $driveRequestSubscriber->onException($exceptionEvent);
            $this->assertInstanceOf(DriveTenantUnavailableException::class, $exceptionEvent->getThrowable());
            $driveTenantContextService->abandonTenant();
        }
        $this->assertTrue((new DriveTenantBreakerService())->isOpen($tenantA));
    }

    public function testTheBackoffOfALongOutageNeverOverflows(): void
    {
        $tenantA = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $driveTenantBreakerService = new DriveTenantBreakerService();
        $driveTenantBreakerService->recordStall('tenant-a');
        // about eleven hours of failed probes
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_breakers SET open_count = 40 WHERE tenant_id = ?', ['tenant-a']);
        $superuserConnection->close();
        $afterFailedProbe = (new DriveTenantBreakerService())->recordProbe($tenantA, false);
        $this->assertTrue($afterFailedProbe->isOpen);
        $this->assertLessThanOrEqual(time() + DriveTenantBreakerService::MAX_PROBE_SECONDS + 5, (int)$afterFailedProbe->probeDueAt);
        $this->assertFalse((new DriveTenantBreakerService())->recordProbe($tenantA, true)->isOpen, 'and a probe still closes it');
    }
}

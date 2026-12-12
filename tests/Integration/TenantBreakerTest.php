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

    public function testAHangingProbeIsKilledAtItsDeadlineAndNeverOpensAClosedBreaker(): void
    {
        $driveTenantsProbe = new DeadlineTestDriveTenantsProbe();
        $driveTenantsProbe->hangingTenantIds = ['tenant-a'];
        $output = new BufferedOutput();
        $startedAt = microtime(true);
        $driveTenantsProbe->runRound(8, $output);
        $this->assertLessThan(10, microtime(true) - $startedAt, 'a hanging probe ends at its deadline');
        $this->assertStringContainsString('tenant tenant-a: hints deadline', $output->fetch());
        $this->assertFalse((new DriveTenantBreakerService())->findState('tenant-a')->isOpen, 'only the tenant\'s calls, fetches and acks open a breaker (plan 3.3.1b)');
        $this->assertFalse((new DriveTenantBreakerService())->findState('tenant-b')->isOpen);
        $tenantA = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $this->assertFalse((new DriveTenantBreakerService())->recordProbe($tenantA, false)->isOpen, 'a failed probe result of a closed breaker is ignored');
        $this->assertFalse((new DriveTenantBreakerService())->findState('tenant-a')->isOpen);
    }

    public function testAHangingHalfOpenProbeKeepsTheBreakerOpenAndBacksOff(): void
    {
        $driveTenantBreakerService = new DriveTenantBreakerService();
        for ($stall = 0; $stall < DriveTenantBreakerService::FAILURE_THRESHOLD; $stall++) {
            $driveTenantBreakerService->recordFailure(DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a'));
        }
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_breakers SET probe_due_at = pg_catalog.now() - interval \'1 second\' WHERE tenant_id = ?', ['tenant-a']);
        $superuserConnection->close();
        $driveTenantsProbe = new DeadlineTestDriveTenantsProbe();
        $driveTenantsProbe->hangingTenantIds = ['tenant-a'];
        $output = new BufferedOutput();
        $driveTenantsProbe->runRound(8, $output);
        $this->assertStringContainsString('tenant tenant-a: deadline (breaker open)', $output->fetch());
        $driveTenantBreakerState = (new DriveTenantBreakerService())->findState('tenant-a');
        $this->assertTrue($driveTenantBreakerState->isOpen);
        $this->assertFalse($driveTenantBreakerState->isProbeDue(time()), 'the next probe waits a longer backoff');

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

    public function testAProbeOfAReadOnlyDatabaseClosesTheBreakerButKeepsItsBackoff(): void
    {
        // review finding: a database that answers reads and refuses writes reset the backoff at every probe, so the
        // breaker flapped at the first backoff forever
        $driveTenantBreakerService = new DriveTenantBreakerService();
        for ($stall = 0; $stall < DriveTenantBreakerService::FAILURE_THRESHOLD; $stall++) {
            $driveTenantBreakerService->recordFailure(DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a'));
        }
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_breakers SET probe_due_at = pg_catalog.now() - interval \'1 second\', open_count = 4 WHERE tenant_id = ?', ['tenant-a']);
        $driveTenantsProbe = new DeadlineTestDriveTenantsProbe();
        $driveTenantsProbe->readOnlyTenantIds = ['tenant-a'];
        $output = new BufferedOutput();
        $driveTenantsProbe->runRound(8, $output);
        $this->assertStringContainsString('tenant tenant-a: ok, read-only (backoff kept)', $output->fetch());
        $breakerRow = $superuserConnection->fetchAssociative('SELECT is_open, open_count FROM ' . static::$controlSchemaName . '.tenant_breakers WHERE tenant_id = ?', ['tenant-a']);
        $this->assertSame([false, 4], [(bool)$breakerRow['is_open'], (int)$breakerRow['open_count']], 'closed, the backoff kept');

        // opened again by its writes, probed by a write-proven probe: the backoff goes
        $superuserConnection->executeStatement('UPDATE ' . static::$controlSchemaName . '.tenant_breakers SET is_open = true, probe_due_at = pg_catalog.now() - interval \'1 second\' WHERE tenant_id = ?', ['tenant-a']);
        \DDD\Infrastructure\Cache\Cache::instance()->delete(DriveTenantBreakerService::buildMirrorKey('tenant-a'));
        $tenantA = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $this->assertFalse((new DriveTenantBreakerService())->recordProbe($tenantA, true, true)->isOpen);
        $this->assertSame(0, (int)$superuserConnection->fetchOne('SELECT open_count FROM ' . static::$controlSchemaName . '.tenant_breakers WHERE tenant_id = ?', ['tenant-a']));
        $superuserConnection->close();
    }

    public function testTheBackoffOfALongOutageNeverOverflows(): void
    {
        $tenantA = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $driveTenantBreakerService = new DriveTenantBreakerService();
        for ($stall = 0; $stall < DriveTenantBreakerService::FAILURE_THRESHOLD; $stall++) {
            $driveTenantBreakerService->recordFailure(DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a'));
        }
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

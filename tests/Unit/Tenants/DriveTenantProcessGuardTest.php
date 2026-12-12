<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Server\CloudDrive\DriveProbesController;
use DDD\Symfony\Commands\CloudDrive\DriveControlStoreApply;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use DDD\Tests\CloudDriveServer\Support\RecordingDriveTenantCommandSubscriber;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * A multi-tenant process whose configuration is incomplete (here: requireActiveScope off) reaches no database: its
 * commands are refused, /readyz is not ready and asks no database (I6, review finding).
 */
class DriveTenantProcessGuardTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        Config::resetSettingOverridesForTest();
    }

    public function testCommandsAreRefusedWithoutRequireActiveScope(): void
    {
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_REFUSED, $this->runThroughSubscriber('app:db:read'));
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_REFUSED, $this->runThroughSubscriber('messenger:consume'));
        $this->assertSame(Command::SUCCESS, $this->runThroughSubscriber('cache:clear'), 'no database command runs');
    }

    public function testReadinessWithoutAnyDatabase(): void
    {
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertSame(Response::HTTP_OK, $this->createProbesController()->getReadiness()->getStatusCode());
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
        $this->tenantFileFixture->install();
        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->createProbesController()->getReadiness()->getStatusCode());
    }

    public function testAllTenantsRefusesDestructiveAndApplyingOptions(): void
    {
        // review finding: --allowDestructive was forwarded to every tenant
        $this->tenantFileFixture->installMultiTenantProcess();
        foreach (['allowDestructive' => 'app:drive:schema:apply', 'apply' => 'app:drive:reconcile'] as $optionName => $commandName) {
            $command = new Command($commandName);
            $command->addOption($optionName, null, InputOption::VALUE_NONE);
            $command->setCode(static fn (): int => Command::SUCCESS);
            $input = new ArrayInput(['--' . $optionName => true, '--all-tenants' => true]);
            $output = new BufferedOutput();
            (new RecordingDriveTenantCommandSubscriber())->onConsoleCommand(new ConsoleCommandEvent($command, $input, $output));
            $this->assertSame(DriveTenantCommandSubscriber::EXIT_REFUSED, $command->run($input, $output), $commandName . ' --' . $optionName);
        }
    }

    public function testAllTenantsSkipsAnOpenBreakerAndStopsAHangingTenant(): void
    {
        // review finding: children ran without a time budget, an open breaker was not skipped
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.' . DriveTenantCommandSubscriber::CHILD_TIMEOUT_SETTING, 1);
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->openBreakerTenantIds = ['tenant-a'];
        $recordingDriveTenantCommandSubscriber->commandLinesByTenantId = ['tenant-b' => ['sleep', '12']];
        $startedAt = microtime(true);
        $exitCode = $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput());
        $this->assertLessThan(10, microtime(true) - $startedAt, 'the hanging tenant was stopped at its budget');
        $this->assertSame(['tenant-b', 'tenant-c'], $recordingDriveTenantCommandSubscriber->startedTenantIds, 'tenant c runs after the hanging tenant b');
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_CHILD_TIMED_OUT, $exitCode);
    }

    public function testAllTenantsRunsUpToParallelTenantsAtOnce(): void
    {
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->commandLinesByTenantId = ['tenant-a' => ['sleep', '2'], 'tenant-b' => ['sleep', '2'], 'tenant-c' => ['sleep', '2']];
        $output = new BufferedOutput();
        $startedAt = microtime(true);
        $this->assertSame(0, $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant($output, 3));
        $this->assertLessThan(5, microtime(true) - $startedAt, 'three tenants of 2 s at once, not one after the other');
        $this->assertSame(['tenant-a', 'tenant-b', 'tenant-c'], $recordingDriveTenantCommandSubscriber->startedTenantIds);
        $this->assertStringContainsString('tenant tenant-c: exit 0', $output->fetch(), 'a summary line per tenant');
    }

    public function testTheMaintenanceRoundIsSharedByTheTenants(): void
    {
        $driveTenantCommandSubscriber = new DriveTenantCommandSubscriber();
        $this->assertSame(295, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 3), '900 s / 3 tenants (§3.3.14), the stop grace left out');
        // review finding: 100 tenants got 9 s each; the share never falls under 60 s (§3.3.14): more run at once
        $this->assertSame(8, $driveTenantCommandSubscriber->findMaintenanceParallel(100, 1));
        $this->assertSame(900, $driveTenantCommandSubscriber->findMaintenanceRoundSeconds(100, 8));
        $this->assertSame(64, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 100, 8));
        // beyond MAX_PARALLEL the round takes longer, the share stays at its minimum
        $this->assertSame(DriveTenantCommandSubscriber::MAX_PARALLEL, $driveTenantCommandSubscriber->findMaintenanceParallel(1000, 1));
        $this->assertGreaterThan(900, $driveTenantCommandSubscriber->findMaintenanceRoundSeconds(1000, DriveTenantCommandSubscriber::MAX_PARALLEL));
        $this->assertSame(DriveTenantCommandSubscriber::MIN_MAINTENANCE_CHILD_SECONDS, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 1000, DriveTenantCommandSubscriber::MAX_PARALLEL));
        \DDD\Infrastructure\Libs\Config::overrideSettingForTest('CloudDrive.Server.' . DriveTenantCommandSubscriber::CHILD_TIMEOUT_SETTING, 30);
        try {
            $this->assertSame(DriveTenantCommandSubscriber::MIN_MAINTENANCE_CHILD_SECONDS, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 3), 'a lower setting never takes maintain under its minimum');
            $this->assertSame(30, $driveTenantCommandSubscriber->findChildTimeoutSeconds('app:drive:schema:apply', 3));
        } finally {
            \DDD\Infrastructure\Libs\Config::resetSettingOverridesForTest();
        }
        $this->assertSame(DriveTenantCommandSubscriber::DEFAULT_CHILD_TIMEOUT_SECONDS, $driveTenantCommandSubscriber->findChildTimeoutSeconds('app:drive:schema:apply', 3), 'the other commands: the setting');
        $this->assertSame(['bin/console', 'app:drive:maintain', '--dryRun'], DriveTenantCommandSubscriber::buildChildArguments(['bin/console', 'app:drive:maintain', '--all-tenants', '--parallel', '4', '--dryRun']));
        $this->assertSame(['bin/console', 'app:drive:maintain'], DriveTenantCommandSubscriber::buildChildArguments(['bin/console', '--parallel=4', 'app:drive:maintain', '--all-tenants']));
    }

    public function testTheWholeMaintenanceRoundStaysWithinItsTimeWhenEveryTenantStalls(): void
    {
        // review finding: the budget was round × parallel / tenants: two waves of stalled tenants took 4/3 of the round
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->maintenanceRoundSecondsOverride = 20;
        $recordingDriveTenantCommandSubscriber->minimumMaintenanceChildSecondsOverride = 2;
        $recordingDriveTenantCommandSubscriber->commandLinesByTenantId = ['tenant-a' => ['sleep', '60'], 'tenant-b' => ['sleep', '60'], 'tenant-c' => ['sleep', '60']];
        $startedAt = microtime(true);
        $exitCode = $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 2, DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME);
        $this->assertLessThanOrEqual(20.0, microtime(true) - $startedAt, 'three stalled tenants, two at once: the round stays within its 20 s');
        $this->assertSame(['tenant-a', 'tenant-b', 'tenant-c'], $recordingDriveTenantCommandSubscriber->startedTenantIds, 'every tenant got its share');
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_CHILD_TIMED_OUT, $exitCode);
    }

    public function testNoMaintenanceChildIsStoppedBeforeItsMinimum(): void
    {
        // review finding: the share 900 s / tenants dropped the 60 s floor of §3.3.14; more children run at once instead
        foreach (['tenant-b', 'tenant-c', 'tenant-d', 'tenant-e', 'tenant-f'] as $tenantId) {
            $this->tenantFileFixture->addTenant($tenantId);
        }
        $this->tenantFileFixture->installMultiTenantProcess();
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->maintenanceRoundSecondsOverride = 12;
        $recordingDriveTenantCommandSubscriber->minimumMaintenanceChildSecondsOverride = 3;
        foreach (['tenant-a', 'tenant-b', 'tenant-c', 'tenant-d', 'tenant-e', 'tenant-f'] as $tenantId) {
            $recordingDriveTenantCommandSubscriber->commandLinesByTenantId[$tenantId] = ['sleep', '60'];
        }
        $output = new BufferedOutput();
        $startedAt = microtime(true);
        $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant($output, 1, DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME);
        $elapsedSeconds = microtime(true) - $startedAt;
        $this->assertCount(6, $recordingDriveTenantCommandSubscriber->startedTenantIds, 'every tenant ran: more at once than --parallel=1');
        $this->assertDoesNotMatchRegularExpression('/stopped after [0-2] s/', $output->fetch(), 'none stopped before its 3 s');
        $this->assertLessThanOrEqual(12.0, $elapsedSeconds, 'and the round kept its time');
    }

    public function testChildrenPastTheirBudgetAreStoppedTogether(): void
    {
        // review finding: timed-out children were stopped one after the other, each ignoring SIGTERM costing its grace
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->maintenanceRoundSecondsOverride = 10;
        $recordingDriveTenantCommandSubscriber->minimumMaintenanceChildSecondsOverride = 2;
        $ignoringTermCommandLine = ['sh', '-c', 'trap "" TERM; sleep 60 & wait; sleep 60'];
        $recordingDriveTenantCommandSubscriber->commandLinesByTenantId = ['tenant-a' => $ignoringTermCommandLine, 'tenant-b' => $ignoringTermCommandLine];
        $startedAt = microtime(true);
        $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 2, DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME);
        $this->assertLessThan(13.0, microtime(true) - $startedAt, 'one shared grace: 5 s budget + 5 s, not + 10 s');
    }

    public function testTheControlStoreIsBootstrappedWithoutATenant(): void
    {
        // review finding: schema:apply enters a tenant, which needs the control store table it is to create
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertSame(Command::SUCCESS, $this->runThroughSubscriber(DriveControlStoreApply::COMMAND_NAME));
        $this->assertNull(\DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService::instance()->getActiveTenant());
    }

    protected function createProbesController(): DriveProbesController
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/readyz'));
        return new DriveProbesController($requestStack);
    }

    protected function runThroughSubscriber(string $commandName): int
    {
        $command = new Command($commandName);
        $command->setCode(static fn (): int => Command::SUCCESS);
        $input = new ArrayInput([]);
        $output = new BufferedOutput();
        (new DriveTenantCommandSubscriber())->onConsoleCommand(new ConsoleCommandEvent($command, $input, $output));
        return $command->run($input, $output);
    }
}

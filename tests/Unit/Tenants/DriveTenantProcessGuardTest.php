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

    public function testASkippedTenantNamesAnOpenBreakerOrTheReadFailureOfTheControlStore(): void
    {
        // field finding: a blocked connection was reported as an open breaker
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->openBreakerTenantIds = ['tenant-a'];
        $recordingDriveTenantCommandSubscriber->unreadBreakerReasonsByTenantId = ['tenant-b' => 'ConnectionException: connection to server at "…" failed: timeout expired'];
        $output = new BufferedOutput();
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_TENANT_UNAVAILABLE, $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant($output));
        $text = $output->fetch();
        $this->assertStringContainsString('tenant tenant-a skipped: its breaker is open', $text);
        $this->assertStringContainsString('tenant tenant-b skipped: the control store could not be read for its breaker (ConnectionException: connection to server at "…" failed: timeout expired)', $text);
        $this->assertStringNotContainsString('tenant tenant-b skipped: its breaker is open', $text);
        $this->assertSame(['tenant-c'], $recordingDriveTenantCommandSubscriber->startedTenantIds);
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
        $this->assertSame(293, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 3), '900 s / 3 tenants (§3.3.14), stop grace and scheduling overhead left out');
        // review finding: the share never falls under 60 s (§3.3.14), and never more than --parallel run at once: the
        // round is planned in whole waves of 60 s + grace + overhead and takes as long as that
        $this->assertSame(900, $driveTenantCommandSubscriber->findMaintenanceRoundSeconds(100, 8), '13 waves of 67 s fit 900 s');
        $this->assertSame(62, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 100, 8));
        $this->assertSame(27 * 67, $driveTenantCommandSubscriber->findMaintenanceRoundSeconds(27, 1), '27 tenants one at a time: 27 whole waves');
        $this->assertSame(DriveTenantCommandSubscriber::MIN_MAINTENANCE_CHILD_SECONDS, $driveTenantCommandSubscriber->findChildTimeoutSeconds(DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME, 27, 1));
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

    public function testNoMaintenanceChildIsStoppedBeforeItsMinimumAndNoneRunsBeyondParallel(): void
    {
        // review findings: the share 900 s / tenants dropped the 60 s floor of §3.3.14; then more children ran at once
        // than --parallel, and the last tenant could be skipped every round: whole waves, each tenant its minimum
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
        $outputText = $output->fetch();
        $this->assertSame(['tenant-a', 'tenant-b', 'tenant-c', 'tenant-d', 'tenant-e', 'tenant-f'], $recordingDriveTenantCommandSubscriber->startedTenantIds, 'every tenant ran, the last one too');
        $this->assertSame(6, substr_count($outputText, 'stopped after 3 s'), 'each its 3 s, none less');
        $this->assertGreaterThanOrEqual(18.0, $elapsedSeconds, 'one at a time (--parallel=1): six budgets of 3 s one after the other');
        $this->assertStringContainsString('longer than its 12 s', $outputText, 'the longer round is announced');
    }

    public function testTheMaintenanceOrderRotatesWithTheRound(): void
    {
        // review finding: every round started in registry order, so the same tenant was always last
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        $startedTenantIdsByRound = [];
        foreach ([0, 1, 2, 3] as $roundNumber) {
            $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
            $recordingDriveTenantCommandSubscriber->maintenanceRoundNumberOverride = $roundNumber;
            $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 1, DriveTenantCommandSubscriber::MAINTAIN_COMMAND_NAME);
            $startedTenantIdsByRound[$roundNumber] = $recordingDriveTenantCommandSubscriber->startedTenantIds;
        }
        $this->assertSame(['tenant-a', 'tenant-b', 'tenant-c'], $startedTenantIdsByRound[0]);
        $this->assertSame(['tenant-b', 'tenant-c', 'tenant-a'], $startedTenantIdsByRound[1]);
        $this->assertSame(['tenant-c', 'tenant-a', 'tenant-b'], $startedTenantIdsByRound[2]);
        $this->assertSame($startedTenantIdsByRound[0], $startedTenantIdsByRound[3]);
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $recordingDriveTenantCommandSubscriber->maintenanceRoundNumberOverride = 1;
        $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 1, 'app:drive:schema:apply');
        $this->assertSame(['tenant-a', 'tenant-b', 'tenant-c'], $recordingDriveTenantCommandSubscriber->startedTenantIds, 'the other commands keep the registry\'s order');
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

    public function testAChildWhoseBudgetEndsDuringAnotherChildsGraceIsStoppedOnTime(): void
    {
        // review finding: stopping children blocked the loop for the whole grace, so a child whose budget ended
        // meanwhile was stopped up to 5 s late
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.' . DriveTenantCommandSubscriber::CHILD_TIMEOUT_SETTING, 2);
        $recordingDriveTenantCommandSubscriber = new RecordingDriveTenantCommandSubscriber();
        $ignoringTermCommandLine = ['sh', '-c', 'trap "" TERM; sleep 60 & wait; sleep 60'];
        // a ignores SIGTERM (budget ends at 2 s, killed at 7 s); b ends after 1 s, so c starts then and its budget
        // ends at 3 s, inside a's grace; c ignores SIGTERM too
        $recordingDriveTenantCommandSubscriber->commandLinesByTenantId = ['tenant-a' => $ignoringTermCommandLine, 'tenant-b' => ['sleep', '1'], 'tenant-c' => $ignoringTermCommandLine];
        $startedAt = microtime(true);
        $recordingDriveTenantCommandSubscriber->runChildrenForEveryTenant(new BufferedOutput(), 2, 'app:drive:schema:apply');
        $this->assertLessThan(10.0, microtime(true) - $startedAt, 'c gets SIGTERM at 3 s and SIGKILL at 8 s, not at 7 s and 12 s');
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

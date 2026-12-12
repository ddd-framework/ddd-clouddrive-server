<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Process\Process;

/**
 * The tenant of a console command (docs/operations.md › Tenants › Commands). Multi-tenant mode only; single-tenant the
 * options are refused and nothing else changes.
 *
 * - Every `app:drive:*` command that works on a tenant's data takes `--tenant=<id>` (the tenant is entered before the
 *   command runs and left after it) or, for the commands of {@see ALL_TENANTS_COMMANDS}, `--all-tenants`: one
 *   subprocess per served tenant, each with `--tenant`, the exit code the worst of them. `app:drive:reconcile` runs
 *   across all tenants only without `--apply` (a report).
 * - {@see PLATFORM_COMMANDS} serve no tenant (the supervisor, the control store's own check).
 * - Symfony's `messenger:*` commands are refused (they would read or delete rows of whatever database answers),
 *   except `messenger:consume` and `messenger:stop-workers`, which the supervisor runs.
 */
class DriveTenantCommandSubscriber implements EventSubscriberInterface
{
    public const string OPTION_TENANT = 'tenant';

    public const string OPTION_ALL_TENANTS = 'all-tenants';

    public const string DRIVE_COMMAND_PREFIX = 'app:drive:';

    public const array PLATFORM_COMMANDS = ['app:drive:queue:supervise', 'app:drive:queue:check-control-store', DriveTenantsProbe::COMMAND_NAME, DriveControlStoreApply::COMMAND_NAME, DriveTenantsFingerprint::COMMAND_NAME, DriveTenantsBreakerReset::COMMAND_NAME, DriveTenantsQueueUnpause::COMMAND_NAME];

    /** Options never forwarded to every tenant at once (`--all-tenants`): run them per tenant, deliberately */
    public const array OPTIONS_REFUSED_FOR_ALL_TENANTS = ['allowDestructive', 'bypassLargeTableGuard', 'apply'];

    /** Seconds one tenant's subprocess of `--all-tenants` may take before it is stopped and the next tenant starts */
    public const string CHILD_TIMEOUT_SETTING = 'settings.tenants.allTenantsChildTimeoutSeconds';

    public const int DEFAULT_CHILD_TIMEOUT_SECONDS = 3600;

    /** Tenant subprocesses of `--all-tenants` at once: `--parallel=<n>` (default 1, at most {@see MAX_PARALLEL}) */
    public const string OPTION_PARALLEL = 'parallel';

    public const int MAX_PARALLEL = 16;

    public const string MAINTAIN_COMMAND_NAME = 'app:drive:maintain';

    /** The round of the maintenance loop the tenants' `maintain` children share (§3.3.14) */
    public const int MAINTENANCE_ROUND_SECONDS = 900;

    /** How long a child stopped at its budget may take to end (SIGTERM, then SIGKILL) */
    public const int CHILD_STOP_GRACE_SECONDS = 5;

    /** A tenant's `maintain` child is never stopped before this (§3.3.14): its share of a round is at least this */
    public const int MIN_MAINTENANCE_CHILD_SECONDS = 60;

    /** The exit code of a tenant's subprocess stopped at its time budget (as `timeout(1)`) */
    public const int EXIT_CHILD_TIMED_OUT = 124;

    /** The exit code reported for a tenant skipped because its breaker is open (EX_TEMPFAIL) */
    public const int EXIT_TENANT_UNAVAILABLE = 75;

    public const array ALL_TENANTS_COMMANDS = ['app:drive:maintain', 'app:drive:schema:apply', 'app:drive:store-probe', 'app:drive:reconcile'];

    public const array ALLOWED_MESSENGER_COMMANDS = ['messenger:consume', 'messenger:stop-workers'];

    public const int EXIT_REFUSED = 64;

    /** Command prefixes that may reach a database; refused in a multi-tenant process whose configuration is incomplete */
    public const array DATABASE_COMMAND_PREFIXES = ['app:', 'messenger:', 'doctrine:', 'dbal:'];

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onConsoleCommand', 64],
            ConsoleEvents::TERMINATE => ['onConsoleTerminate', -64],
        ];
    }

    public function onConsoleCommand(ConsoleCommandEvent $consoleCommandEvent): void
    {
        $command = $consoleCommandEvent->getCommand();
        $commandName = (string)$command?->getName();
        $isDriveTenantCommand = str_starts_with($commandName, self::DRIVE_COMMAND_PREFIX) && !in_array($commandName, self::PLATFORM_COMMANDS, true);
        $driveTenantContextService = DriveTenantContextService::instance();
        $isMultiTenantMode = $driveTenantContextService->isMultiTenantMode();
        if ($command === null) {
            return;
        }
        if ($isMultiTenantMode && $this->isDatabaseCommand($commandName)) {
            $configurationError = $driveTenantContextService->findMultiTenantConfigurationError();
            if ($configurationError !== null) {
                // without requireActiveScope a command would reach the DEFAULT database (I6): nothing runs
                $this->refuse($consoleCommandEvent, sprintf('%s is refused: this process cannot serve tenants (%s).', $commandName, $configurationError));
                return;
            }
        }
        if ($isMultiTenantMode && str_starts_with($commandName, 'messenger:') && !in_array($commandName, self::ALLOWED_MESSENGER_COMMANDS, true)) {
            $this->refuse($consoleCommandEvent, sprintf('%s is not available in multi-tenant mode (the app:drive:queue:* commands take --tenant).', $commandName));
            return;
        }
        if (!$isDriveTenantCommand) {
            return;
        }
        $this->addTenantOptions($command, $consoleCommandEvent->getInput());
        $input = $consoleCommandEvent->getInput();
        $tenantId = $input->getOption(self::OPTION_TENANT);
        $isAllTenants = (bool)$input->getOption(self::OPTION_ALL_TENANTS);
        if (!$isMultiTenantMode) {
            if ($tenantId !== null || $isAllTenants) {
                $this->refuse($consoleCommandEvent, '--tenant and --all-tenants exist in multi-tenant mode only (no tenant file).');
            }
            return;
        }
        if (($tenantId === null) === !$isAllTenants) {
            $this->refuse($consoleCommandEvent, sprintf('%s needs exactly one of --tenant=<id> and --all-tenants in multi-tenant mode.', $commandName));
            return;
        }
        if ($isAllTenants) {
            if (!in_array($commandName, self::ALL_TENANTS_COMMANDS, true)) {
                $this->refuse($consoleCommandEvent, sprintf('%s runs for one tenant at a time (--tenant=<id>).', $commandName));
                return;
            }
            foreach (self::OPTIONS_REFUSED_FOR_ALL_TENANTS as $refusedOptionName) {
                if ($input->hasOption($refusedOptionName) && $input->getOption($refusedOptionName)) {
                    // a destructive or applying run is a decision per tenant, never one for all of them (§3.3.14)
                    $this->refuse($consoleCommandEvent, sprintf('%s --%s runs for one tenant at a time (--tenant=<id>), never with --all-tenants.', $commandName, $refusedOptionName));
                    return;
                }
            }
            $exitCode = $this->runForEveryTenant($consoleCommandEvent->getOutput(), max(1, (int)($input->getOption(self::OPTION_PARALLEL) ?? 1)), $commandName);
            $command->setCode(static fn (): int => $exitCode);
            return;
        }
        $driveTenant = $driveTenantContextService->getRegistry()->findServedTenant((string)$tenantId);
        if ($driveTenant === null) {
            $this->refuse($consoleCommandEvent, sprintf('The tenant "%s" is not served (unknown, disabled or skipped: see app:drive:store-probe and the tenant file).', (string)$tenantId));
            return;
        }
        $driveTenantContextService->enterTenant($driveTenant);
    }

    public function isDatabaseCommand(string $commandName): bool
    {
        foreach (self::DATABASE_COMMAND_PREFIXES as $databaseCommandPrefix) {
            if (str_starts_with($commandName, $databaseCommandPrefix)) {
                return true;
            }
        }
        return false;
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $consoleTerminateEvent): void
    {
        DriveTenantContextService::instance()->abandonTenant();
    }

    /**
     * The options on the command's definition, the input bound again (the application ignored them on its first bind).
     * Also on its native definition: `Command::run()` merges the application's definition into a new one built from
     * the native one and binds the input again, which would drop options added to the merged one only.
     */
    protected function addTenantOptions(Command $command, InputInterface $input): void
    {
        foreach ([$command->getNativeDefinition(), $command->getDefinition()] as $inputDefinition) {
            if (!$inputDefinition->hasOption(self::OPTION_TENANT)) {
                $inputDefinition->addOption(new InputOption(self::OPTION_TENANT, null, InputOption::VALUE_REQUIRED, 'Multi-tenant mode: the tenant to run for'));
            }
            if (!$inputDefinition->hasOption(self::OPTION_ALL_TENANTS)) {
                $inputDefinition->addOption(new InputOption(self::OPTION_ALL_TENANTS, null, InputOption::VALUE_NONE, 'Multi-tenant mode: once per served tenant, each in its own process'));
            }
            if (!$inputDefinition->hasOption(self::OPTION_PARALLEL)) {
                $inputDefinition->addOption(new InputOption(self::OPTION_PARALLEL, null, InputOption::VALUE_REQUIRED, 'Multi-tenant mode, with --all-tenants: tenant processes at once', '1'));
            }
        }
        $input->bind($command->getDefinition());
    }

    /**
     * One process per served tenant with the same arguments and `--tenant=<id>`, at most `--parallel` (default 1) at
     * once; the worst exit code. A process never serves two tenants, so nothing of one tenant's run stays in memory for
     * the next. Each subprocess has a time budget ({@see findChildTimeoutSeconds()}): a tenant that hangs is stopped
     * ({@see EXIT_CHILD_TIMED_OUT}) and the next one starts. A tenant whose breaker is open is skipped
     * ({@see EXIT_TENANT_UNAVAILABLE}): its database or store is known to fail. A child's output is printed whole when
     * it ends, under its tenant's line, then one summary line per tenant. `app:drive:maintain` shares one round among
     * the tenants ({@see findMaintenanceRoundSeconds()}): each child gets at least {@see getMinimumMaintenanceChildSeconds()};
     * when the tenants do not fit the round at `--parallel`, more run at once ({@see findMaintenanceParallel()}, at most
     * {@see MAX_PARALLEL}), and beyond that the round takes longer. No child runs past the round's end (its stop grace
     * included), however many tenants stall; a tenant that could not get its minimum before it is left to the next round
     * ({@see EXIT_CHILD_TIMED_OUT}). Children past their budget are stopped together, so the grace is spent once.
     */
    protected function runForEveryTenant(OutputInterface $output, int $parallel = 1, string $commandName = ''): int
    {
        $worstExitCode = Command::SUCCESS;
        $arguments = static::buildChildArguments((array)($_SERVER['argv'] ?? []));
        $tenantsToRun = [];
        foreach (DriveTenantContextService::instance()->getRegistry()->tenants->getElements() as $driveTenant) {
            if (!$driveTenant->isEnabled) {
                continue;
            }
            if ($this->isTenantBreakerOpen($driveTenant)) {
                $output->writeln(sprintf('<comment>tenant %s skipped: its breaker is open</comment>', $driveTenant->id));
                $worstExitCode = max($worstExitCode, self::EXIT_TENANT_UNAVAILABLE);
                continue;
            }
            $tenantsToRun[] = $driveTenant;
        }
        $parallel = max(1, min(self::MAX_PARALLEL, $parallel));
        $isMaintenance = $commandName === self::MAINTAIN_COMMAND_NAME;
        if ($isMaintenance) {
            $parallel = $this->findMaintenanceParallel(count($tenantsToRun), $parallel);
        }
        $childTimeoutSeconds = $this->findChildTimeoutSeconds($commandName, count($tenantsToRun), $parallel);
        $roundEndsAt = $isMaintenance
            ? microtime(true) + $this->findMaintenanceRoundSeconds(count($tenantsToRun), $parallel) - self::CHILD_STOP_GRACE_SECONDS
            : null;
        /** @var Process[] $runningProcesses method-local, by tenant id */
        $runningProcesses = [];
        /** @var array<string, int> $exitCodesByTenantId method-local */
        $exitCodesByTenantId = [];
        /** @var array<string, float> $deadlinesByTenantId method-local: when each running child's budget ends */
        $deadlinesByTenantId = [];
        /** @var array<string, int> $budgetSecondsByTenantId method-local */
        $budgetSecondsByTenantId = [];
        while ($tenantsToRun !== [] || $runningProcesses !== []) {
            while ($tenantsToRun !== [] && count($runningProcesses) < $parallel) {
                $driveTenant = array_shift($tenantsToRun);
                $tenantTimeoutSeconds = $childTimeoutSeconds;
                if ($roundEndsAt !== null) {
                    $remainingRoundSeconds = (int)floor($roundEndsAt - microtime(true));
                    if ($remainingRoundSeconds < min($childTimeoutSeconds, $this->getMinimumMaintenanceChildSeconds())) {
                        $output->writeln(sprintf('<comment>tenant %s not run: the maintenance round\'s %d s are spent (the next round runs it)</comment>', $driveTenant->id, $this->getMaintenanceRoundSeconds()));
                        $exitCodesByTenantId[$driveTenant->id] = self::EXIT_CHILD_TIMED_OUT;
                        $worstExitCode = max($worstExitCode, self::EXIT_CHILD_TIMED_OUT);
                        continue;
                    }
                    $tenantTimeoutSeconds = min($tenantTimeoutSeconds, $remainingRoundSeconds);
                }
                $process = $this->createTenantChildProcess([PHP_BINARY, ...$arguments, '--' . self::OPTION_TENANT . '=' . $driveTenant->id], $driveTenant->id);
                // the budget is kept here, not by the process's own timeout (which kills at once, without the grace)
                $process->setTimeout(null);
                $process->start();
                $runningProcesses[$driveTenant->id] = $process;
                $budgetSecondsByTenantId[$driveTenant->id] = max(1, $tenantTimeoutSeconds);
                $deadlinesByTenantId[$driveTenant->id] = microtime(true) + max(1, $tenantTimeoutSeconds);
            }
            /** @var Process[] $timedOutProcesses method-local, by tenant id */
            $timedOutProcesses = [];
            foreach ($runningProcesses as $tenantId => $process) {
                $isTimedOut = $process->isRunning() && microtime(true) >= $deadlinesByTenantId[$tenantId];
                if (!$isTimedOut && $process->isRunning()) {
                    continue;
                }
                unset($runningProcesses[$tenantId]);
                if ($isTimedOut) {
                    $timedOutProcesses[$tenantId] = $process;
                    continue;
                }
                $output->writeln(sprintf('<info>tenant %s</info>', $tenantId));
                $output->write($process->getOutput() . $process->getErrorOutput());
                $exitCodesByTenantId[$tenantId] = (int)$process->getExitCode();
                $worstExitCode = max($worstExitCode, $exitCodesByTenantId[$tenantId]);
            }
            $this->stopProcessesTogether($timedOutProcesses);
            foreach ($timedOutProcesses as $tenantId => $process) {
                $output->writeln(sprintf('<info>tenant %s</info>', $tenantId));
                $output->write($process->getOutput() . $process->getErrorOutput());
                $output->writeln(sprintf('<error>tenant %s stopped after %d s (its time budget)</error>', $tenantId, $budgetSecondsByTenantId[$tenantId]));
                $exitCodesByTenantId[$tenantId] = self::EXIT_CHILD_TIMED_OUT;
                $worstExitCode = max($worstExitCode, self::EXIT_CHILD_TIMED_OUT);
            }
            if ($runningProcesses !== []) {
                usleep(50000);
            }
        }
        foreach ($exitCodesByTenantId as $tenantId => $exitCode) {
            $output->writeln(sprintf('tenant %s: exit %d', $tenantId, $exitCode));
        }
        return $worstExitCode;
    }

    /**
     * Stops children past their budget together: SIGTERM to all of them, one shared grace
     * ({@see CHILD_STOP_GRACE_SECONDS}), then SIGKILL to those still running
     *
     * @param Process[] $processes
     */
    protected function stopProcessesTogether(array $processes): void
    {
        if ($processes === []) {
            return;
        }
        foreach ($processes as $process) {
            try {
                if ($process->isRunning()) {
                    $process->signal(15);
                }
            } catch (\Throwable) {
            }
        }
        $graceEndsAt = microtime(true) + self::CHILD_STOP_GRACE_SECONDS;
        do {
            $isAnyRunning = false;
            foreach ($processes as $process) {
                $isAnyRunning = $isAnyRunning || $process->isRunning();
            }
            if ($isAnyRunning) {
                usleep(50000);
            }
        } while ($isAnyRunning && microtime(true) < $graceEndsAt);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    /**
     * The tenants' `maintain` children at once: `--parallel`, raised (at most {@see MAX_PARALLEL}) until every tenant
     * fits one round ({@see getMaintenanceRoundSeconds()}) with its minimum share and its stop grace
     */
    public function findMaintenanceParallel(int $tenantCount, int $parallel): int
    {
        $parallel = max(1, min(self::MAX_PARALLEL, $parallel));
        if ($tenantCount < 1) {
            return $parallel;
        }
        $slotSeconds = $this->getMinimumMaintenanceChildSeconds() + self::CHILD_STOP_GRACE_SECONDS;
        $neededParallel = (int)ceil($tenantCount * $slotSeconds / max(1, $this->getMaintenanceRoundSeconds()));
        return max($parallel, min(self::MAX_PARALLEL, $neededParallel));
    }

    /**
     * The seconds of one maintenance round of `$tenantCount` tenants, `$parallel` at once: {@see getMaintenanceRoundSeconds()},
     * longer only when even {@see MAX_PARALLEL} children at once cannot give every tenant its minimum share
     */
    public function findMaintenanceRoundSeconds(int $tenantCount, int $parallel): int
    {
        $waveCount = (int)ceil(max(1, $tenantCount) / max(1, $parallel));
        return max($this->getMaintenanceRoundSeconds(), $waveCount * ($this->getMinimumMaintenanceChildSeconds() + self::CHILD_STOP_GRACE_SECONDS));
    }

    /**
     * The time budget of one tenant's subprocess: for `app:drive:maintain` its share of one round, the round divided by
     * the waves of `$parallel` children (§3.3.14; the stop grace of each wave left out; the next run resumes where it
     * stopped), never below {@see getMinimumMaintenanceChildSeconds()} (also not below it by {@see CHILD_TIMEOUT_SETTING});
     * the other commands: {@see CHILD_TIMEOUT_SETTING} (default {@see DEFAULT_CHILD_TIMEOUT_SECONDS})
     */
    public function findChildTimeoutSeconds(string $commandName, int $tenantCount, int $parallel = 1): int
    {
        $childTimeoutSeconds = max(1, (int)(DriveServerSettings::get(self::CHILD_TIMEOUT_SETTING) ?? self::DEFAULT_CHILD_TIMEOUT_SECONDS));
        if ($commandName !== self::MAINTAIN_COMMAND_NAME || $tenantCount < 1) {
            return $childTimeoutSeconds;
        }
        $waveCount = (int)ceil($tenantCount / max(1, $parallel));
        $shareSeconds = intdiv($this->findMaintenanceRoundSeconds($tenantCount, $parallel), $waveCount) - self::CHILD_STOP_GRACE_SECONDS;
        return max($this->getMinimumMaintenanceChildSeconds(), min($childTimeoutSeconds, $shareSeconds));
    }

    /** {@see MIN_MAINTENANCE_CHILD_SECONDS} */
    protected function getMinimumMaintenanceChildSeconds(): int
    {
        return self::MIN_MAINTENANCE_CHILD_SECONDS;
    }

    /** The round of the maintenance loop ({@see MAINTENANCE_ROUND_SECONDS}) */
    protected function getMaintenanceRoundSeconds(): int
    {
        return self::MAINTENANCE_ROUND_SECONDS;
    }

    /**
     * The arguments of the parent for a child: without `--all-tenants` and `--parallel` (both spellings)
     *
     * @param string[] $parentArguments
     * @return string[]
     */
    public static function buildChildArguments(array $parentArguments): array
    {
        $childArguments = [];
        $isParallelValueNext = false;
        foreach ($parentArguments as $argument) {
            $argument = (string)$argument;
            if ($isParallelValueNext) {
                $isParallelValueNext = false;
                continue;
            }
            if ($argument === '--' . self::OPTION_ALL_TENANTS || str_starts_with($argument, '--' . self::OPTION_PARALLEL . '=')) {
                continue;
            }
            if ($argument === '--' . self::OPTION_PARALLEL) {
                $isParallelValueNext = true;
                continue;
            }
            $childArguments[] = $argument;
        }
        return $childArguments;
    }

    protected function isTenantBreakerOpen(DriveTenant $driveTenant): bool
    {
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        return $driveTenantBreakerService->isOpen($driveTenant);
    }

    /**
     * The subprocess of one tenant (an argument array, no shell)
     *
     * @param string[] $commandLine
     */
    protected function createTenantChildProcess(array $commandLine, string $tenantId): Process
    {
        return new Process($commandLine);
    }

    protected function refuse(ConsoleCommandEvent $consoleCommandEvent, string $message): void
    {
        $consoleCommandEvent->getOutput()->writeln('<error>' . $message . '</error>');
        $consoleCommandEvent->getCommand()?->setCode(static fn (): int => self::EXIT_REFUSED);
    }
}

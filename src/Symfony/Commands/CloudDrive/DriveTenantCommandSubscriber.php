<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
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

    public const array PLATFORM_COMMANDS = ['app:drive:queue:supervise', 'app:drive:queue:check-control-store', DriveTenantsProbe::COMMAND_NAME, DriveControlStoreApply::COMMAND_NAME, DriveTenantsFingerprint::COMMAND_NAME, DriveTenantsCheck::COMMAND_NAME, DriveTenantsBreakerReset::COMMAND_NAME, DriveTenantsQueueUnpause::COMMAND_NAME];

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

    /** What starting and collecting one child costs beside its budget and stop grace, planned into every wave */
    public const int MAINTENANCE_SCHEDULING_OVERHEAD_SECONDS = 2;

    /** The exit code of a tenant's subprocess stopped at its time budget (as `timeout(1)`) */
    public const int EXIT_CHILD_TIMED_OUT = 124;

    /** The exit code reported for a tenant skipped because its breaker is open (EX_TEMPFAIL) */
    public const int EXIT_TENANT_UNAVAILABLE = 75;

    public const array ALL_TENANTS_COMMANDS = ['app:drive:maintain', 'app:drive:schema:apply', 'app:drive:store-probe', 'app:drive:reconcile', DriveIndexProvision::COMMAND_NAME, DriveIndexReconcile::COMMAND_NAME, DriveIndexStatus::COMMAND_NAME, DriveIndexFillMissingVectors::COMMAND_NAME, DriveIndexCompactQueue::COMMAND_NAME, DriveScanRescanBlockedByScanLimit::COMMAND_NAME, DriveDerivativesBackfill::COMMAND_NAME, DriveIndexTextBackfill::COMMAND_NAME, DriveRenditionsRetryFailed::COMMAND_NAME];

    public const array ALLOWED_MESSENGER_COMMANDS = ['messenger:consume', 'messenger:stop-workers'];

    /**
     * The onboarding commands: with `--tenant` they also run for an entry with `enabled: false` (verified like a served
     * one: secrets, fingerprints, no shared database or bucket), so a new entry gets its schema and its store check
     * before a request or job can reach it (docs/operations.md › Onboarding a tenant). Never with `--all-tenants`.
     */
    public const array DISABLED_TENANT_COMMANDS = ['app:drive:schema:apply', 'app:drive:store-probe', 'app:drive:index:drop'];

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
        $driveTenantRegistry = $driveTenantContextService->getRegistry();
        $driveTenant = in_array($commandName, self::DISABLED_TENANT_COMMANDS, true)
            ? $driveTenantRegistry->findVerifiedTenant((string)$tenantId)
            : $driveTenantRegistry->findServedTenant((string)$tenantId);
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
     * the tenants in whole waves of `--parallel` children, never more at once ({@see findMaintenanceRoundSeconds()}):
     * each child gets the same budget, at least {@see getMinimumMaintenanceChildSeconds()}, and every tenant runs; when
     * the waves do not fit {@see getMaintenanceRoundSeconds()} the round takes longer, with a warning. The tenants start
     * in an order rotated by the round's number ({@see findMaintenanceRoundNumber()}), so none is always last. Children past their
     * budget are stopped each at its own deadline, their graces running side by side.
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
            $driveTenantBreakerState = $this->findTenantBreakerState($driveTenant);
            if ($driveTenantBreakerState->isOpen) {
                // an open breaker only when the store says so; a store that cannot be read is named with its failure
                $output->writeln($driveTenantBreakerState->isUnread()
                    ? sprintf('<comment>tenant %s skipped: the control store could not be read for its breaker (%s)</comment>', $driveTenant->id, $driveTenantBreakerState->unreadReason)
                    : sprintf('<comment>tenant %s skipped: its breaker is open</comment>', $driveTenant->id));
                $worstExitCode = max($worstExitCode, self::EXIT_TENANT_UNAVAILABLE);
                continue;
            }
            $tenantsToRun[] = $driveTenant;
        }
        $parallel = max(1, min(self::MAX_PARALLEL, $parallel));
        $childTimeoutSeconds = $this->findChildTimeoutSeconds($commandName, count($tenantsToRun), $parallel);
        if ($commandName === self::MAINTAIN_COMMAND_NAME && $tenantsToRun !== []) {
            $roundSeconds = $this->findMaintenanceRoundSeconds(count($tenantsToRun), $parallel);
            if ($roundSeconds > $this->getMaintenanceRoundSeconds()) {
                $output->writeln(sprintf(
                    '<comment>the maintenance round of %d tenants at --parallel=%d takes up to %d s, longer than its %d s: every tenant keeps its %d s; raise --parallel to shorten it</comment>',
                    count($tenantsToRun),
                    $parallel,
                    $roundSeconds,
                    $this->getMaintenanceRoundSeconds(),
                    $childTimeoutSeconds
                ));
            }
            // rotated by the round: the tenant that started last this round starts earlier in the next
            $startOffset = $this->findMaintenanceRoundNumber() % count($tenantsToRun);
            $tenantsToRun = [...array_slice($tenantsToRun, $startOffset), ...array_slice($tenantsToRun, 0, $startOffset)];
        }
        /** @var Process[] $runningProcesses method-local, by tenant id */
        $runningProcesses = [];
        /** @var array<string, int> $exitCodesByTenantId method-local */
        $exitCodesByTenantId = [];
        /** @var array<string, float> $deadlinesByTenantId method-local: when each running child's budget ends */
        $deadlinesByTenantId = [];
        /** @var array<string, int> $budgetSecondsByTenantId method-local */
        $budgetSecondsByTenantId = [];
        /** @var array<string, float> $killAtByTenantId method-local: children stopped at their budget, SIGKILL due then */
        $killAtByTenantId = [];
        while ($tenantsToRun !== [] || $runningProcesses !== []) {
            // a child being stopped still holds its slot: never more than --parallel processes alive
            while ($tenantsToRun !== [] && count($runningProcesses) < $parallel) {
                $driveTenant = array_shift($tenantsToRun);
                $tenantTimeoutSeconds = $childTimeoutSeconds;
                $process = $this->createTenantChildProcess([PHP_BINARY, ...$arguments, '--' . self::OPTION_TENANT . '=' . $driveTenant->id], $driveTenant->id);
                // the budget is kept here, not by the process's own timeout (which kills at once, without the grace)
                $process->setTimeout(null);
                $process->start();
                $runningProcesses[$driveTenant->id] = $process;
                $budgetSecondsByTenantId[$driveTenant->id] = max(1, $tenantTimeoutSeconds);
                $deadlinesByTenantId[$driveTenant->id] = microtime(true) + max(1, $tenantTimeoutSeconds);
            }
            $now = microtime(true);
            foreach ($runningProcesses as $tenantId => $process) {
                $isRunning = $process->isRunning();
                if ($isRunning && !isset($killAtByTenantId[$tenantId]) && $now >= $deadlinesByTenantId[$tenantId]) {
                    // past its budget: SIGTERM now, SIGKILL after the grace; the loop goes on meanwhile, so the
                    // deadlines of the other children are kept and children past their budget share one grace
                    $this->signalProcessQuietly($process, 15);
                    $killAtByTenantId[$tenantId] = $now + self::CHILD_STOP_GRACE_SECONDS;
                    continue;
                }
                if ($isRunning && isset($killAtByTenantId[$tenantId]) && $now >= $killAtByTenantId[$tenantId]) {
                    $process->stop(0);
                    $isRunning = false;
                }
                if ($isRunning) {
                    continue;
                }
                unset($runningProcesses[$tenantId]);
                $output->writeln(sprintf('<info>tenant %s</info>', $tenantId));
                $output->write($process->getOutput() . $process->getErrorOutput());
                if (isset($killAtByTenantId[$tenantId])) {
                    $output->writeln(sprintf('<error>tenant %s stopped after %d s (its time budget)</error>', $tenantId, $budgetSecondsByTenantId[$tenantId]));
                    $exitCodesByTenantId[$tenantId] = self::EXIT_CHILD_TIMED_OUT;
                } else {
                    $exitCodesByTenantId[$tenantId] = (int)$process->getExitCode();
                }
                $worstExitCode = max($worstExitCode, $exitCodesByTenantId[$tenantId]);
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

    /** Sends a signal to a child that may have ended meanwhile */
    protected function signalProcessQuietly(Process $process, int $signal): void
    {
        try {
            if ($process->isRunning()) {
                $process->signal($signal);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * The seconds of one maintenance round of `$tenantCount` tenants, `$parallel` at once, planned in whole waves:
     * {@see getMaintenanceRoundSeconds()}, longer when the waves of `--parallel` children with their minimum share, stop
     * grace and scheduling overhead ({@see MAINTENANCE_SCHEDULING_OVERHEAD_SECONDS}) do not fit it (more never run at once)
     */
    public function findMaintenanceRoundSeconds(int $tenantCount, int $parallel): int
    {
        $waveCount = (int)ceil(max(1, $tenantCount) / max(1, min(self::MAX_PARALLEL, $parallel)));
        return max($this->getMaintenanceRoundSeconds(), $waveCount * ($this->getMinimumMaintenanceChildSeconds() + self::CHILD_STOP_GRACE_SECONDS + self::MAINTENANCE_SCHEDULING_OVERHEAD_SECONDS));
    }

    /**
     * The time budget of one tenant's subprocess: for `app:drive:maintain` its share of one round, the round divided by
     * the waves of `$parallel` children (§3.3.14; each wave's stop grace and scheduling overhead left out; the next run
     * resumes where it stopped), never below {@see getMinimumMaintenanceChildSeconds()} (also not below it by
     * {@see CHILD_TIMEOUT_SETTING}); the other commands: {@see CHILD_TIMEOUT_SETTING} (default {@see DEFAULT_CHILD_TIMEOUT_SECONDS})
     */
    public function findChildTimeoutSeconds(string $commandName, int $tenantCount, int $parallel = 1): int
    {
        $childTimeoutSeconds = max(1, (int)(DriveServerSettings::get(self::CHILD_TIMEOUT_SETTING) ?? self::DEFAULT_CHILD_TIMEOUT_SECONDS));
        if ($commandName !== self::MAINTAIN_COMMAND_NAME || $tenantCount < 1) {
            return $childTimeoutSeconds;
        }
        $waveCount = (int)ceil($tenantCount / max(1, min(self::MAX_PARALLEL, $parallel)));
        $shareSeconds = intdiv($this->findMaintenanceRoundSeconds($tenantCount, $parallel), $waveCount) - self::CHILD_STOP_GRACE_SECONDS - self::MAINTENANCE_SCHEDULING_OVERHEAD_SECONDS;
        return max($this->getMinimumMaintenanceChildSeconds(), min($childTimeoutSeconds, $shareSeconds));
    }

    /**
     * The number of this maintenance round, counted in the control store
     * ({@see DriveControlStoreService::advanceMaintenanceRoundNumber()}): the start of the tenants' order moves on by one
     * tenant per round, so each is first once in every so many rounds and none is always last. A store that cannot
     * count it: a random start (never the same tenant last for good)
     */
    protected function findMaintenanceRoundNumber(): int
    {
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            return $driveControlStoreService->advanceMaintenanceRoundNumber(self::MAINTAIN_COMMAND_NAME);
        } catch (\Throwable) {
            return random_int(0, PHP_INT_MAX);
        }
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
        return $this->findTenantBreakerState($driveTenant)->isOpen;
    }

    /** The tenant's breaker as the store holds it, or unread (open, fail closed) with the read failure */
    protected function findTenantBreakerState(DriveTenant $driveTenant): DriveTenantBreakerState
    {
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        return $driveTenantBreakerService->findState($driveTenant->id);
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

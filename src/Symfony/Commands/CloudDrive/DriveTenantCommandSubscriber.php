<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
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

    public const array PLATFORM_COMMANDS = ['app:drive:queue:supervise', 'app:drive:queue:check-control-store', DriveTenantsProbe::COMMAND_NAME];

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
            if (!in_array($commandName, self::ALL_TENANTS_COMMANDS, true) || ($commandName === 'app:drive:reconcile' && $input->hasOption('apply') && $input->getOption('apply'))) {
                $this->refuse($consoleCommandEvent, sprintf('%s runs for one tenant at a time (--tenant=<id>).', $commandName));
                return;
            }
            $exitCode = $this->runForEveryTenant($consoleCommandEvent->getOutput());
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

    /** The options on the command's definition, the input bound again (the application ignored them on its first bind) */
    protected function addTenantOptions(Command $command, InputInterface $input): void
    {
        $inputDefinition = $command->getDefinition();
        if (!$inputDefinition->hasOption(self::OPTION_TENANT)) {
            $inputDefinition->addOption(new InputOption(self::OPTION_TENANT, null, InputOption::VALUE_REQUIRED, 'Multi-tenant mode: the tenant to run for'));
        }
        if (!$inputDefinition->hasOption(self::OPTION_ALL_TENANTS)) {
            $inputDefinition->addOption(new InputOption(self::OPTION_ALL_TENANTS, null, InputOption::VALUE_NONE, 'Multi-tenant mode: once per served tenant, each in its own process'));
        }
        $input->bind($inputDefinition);
    }

    /**
     * One process per served tenant with the same arguments and `--tenant=<id>`; the worst exit code. A process never
     * serves two tenants, so nothing of one tenant's run stays in memory for the next.
     */
    protected function runForEveryTenant(OutputInterface $output): int
    {
        $worstExitCode = Command::SUCCESS;
        $arguments = array_values(array_filter((array)($_SERVER['argv'] ?? []), static fn (mixed $argument): bool => $argument !== '--' . self::OPTION_ALL_TENANTS));
        foreach (DriveTenantContextService::instance()->getRegistry()->tenants->getElements() as $driveTenant) {
            if (!$driveTenant->isEnabled) {
                continue;
            }
            $output->writeln(sprintf('<info>tenant %s</info>', $driveTenant->id));
            $process = new Process([PHP_BINARY, ...$arguments, '--' . self::OPTION_TENANT . '=' . $driveTenant->id]);
            $process->setTimeout(null);
            $exitCode = $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer);
            });
            $worstExitCode = max($worstExitCode, $exitCode);
        }
        return $worstExitCode;
    }

    protected function refuse(ConsoleCommandEvent $consoleCommandEvent, string $message): void
    {
        $consoleCommandEvent->getOutput()->writeln('<error>' . $message . '</error>');
        $consoleCommandEvent->getCommand()?->setCode(static fn (): int => self::EXIT_REFUSED);
    }
}

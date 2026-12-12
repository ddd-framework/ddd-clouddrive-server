<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The prober loop of a multi-tenant deployment (docs/operations.md › Tenants › Breaker and prober; plan §3.3.1b,
 * §3.3.5d). One per deployment, beside the maintenance, never in a consumer. Every round
 * ({@see ROUND_SECONDS}) it probes each served tenant in a subprocess of its own (`--probeTenant`), at most
 * {@see DEFAULT_PARALLEL} at once, each killed after {@see PROBE_DEADLINE_SECONDS}: the subprocess enters the tenant
 * (server identity check included), asks its database and sets the work hints of its waiting jobs. A tenant whose
 * breaker is open is probed only when its backoff is over; a successful probe closes it, a failed one doubles the
 * backoff (30 s up to 30 min). A silent tenant database costs one killed subprocess, never a consumer or a web slot.
 * The loop itself holds no tenant connection.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Multi-tenant: probes every tenant in a subprocess with a deadline (breaker half-open probes, work hints)')]
class DriveTenantsProbe extends Command
{
    public const string COMMAND_NAME = 'app:drive:tenants:probe';

    public const string OPTION_PROBE_TENANT = 'probeTenant';

    public const int ROUND_SECONDS = 30;

    public const int PROBE_DEADLINE_SECONDS = 10;

    public const int DEFAULT_PARALLEL = 8;

    /** The exit code of a probe whose tenant database answers but takes no writes (read-only, a standby) */
    public const int EXIT_CODE_READ_ONLY = 3;

    protected function configure(): void
    {
        $this
            ->addOption('rounds', null, InputOption::VALUE_REQUIRED, 'Stop after this many rounds (0: run until stopped)', '0')
            ->addOption('parallel', null, InputOption::VALUE_REQUIRED, 'Probe subprocesses at once', (string)self::DEFAULT_PARALLEL)
            ->addOption(self::OPTION_PROBE_TENANT, null, InputOption::VALUE_REQUIRED, 'Internal: probe this one tenant in this process (the subprocess)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            $output->writeln('<error>The prober runs in multi-tenant mode only (no tenant file).</error>');
            return Command::FAILURE;
        }
        $probeTenantId = $input->getOption(self::OPTION_PROBE_TENANT);
        if (is_string($probeTenantId) && $probeTenantId !== '') {
            return $this->probeTenantInThisProcess($probeTenantId, $output);
        }
        $rounds = max(0, (int)$input->getOption('rounds'));
        $parallel = max(1, (int)$input->getOption('parallel'));
        for ($round = 1; $rounds === 0 || $round <= $rounds; $round++) {
            $roundStartedAt = time();
            $this->runRound($parallel, $output);
            if ($rounds !== 0 && $round >= $rounds) {
                break;
            }
            sleep(max(0, self::ROUND_SECONDS - (time() - $roundStartedAt)));
        }
        return Command::SUCCESS;
    }

    /** One round over the served tenants: subprocesses with a deadline, their results into the breakers */
    public function runRound(int $parallel, OutputInterface $output): void
    {
        $driveTenantBreakerService = $this->getDriveTenantBreakerService();
        $now = time();
        $tenantsToProbe = [];
        /** @var array<string, bool> $isHalfOpenProbeByTenantId method-local: whether the tenant's breaker was open */
        $isHalfOpenProbeByTenantId = [];
        foreach (DriveTenantContextService::instance()->getRegistry()->tenants->getElements() as $driveTenant) {
            if (!$driveTenant->isEnabled) {
                continue;
            }
            $driveTenantBreakerState = $driveTenantBreakerService->findState($driveTenant->id);
            if ($driveTenantBreakerState->isOpen && !$driveTenantBreakerState->isProbeDue($now)) {
                continue;
            }
            // an open breaker whose backoff is over: the half-open probe; a closed one: the work hints only
            $tenantsToProbe[] = $driveTenant;
            $isHalfOpenProbeByTenantId[$driveTenant->id] = $driveTenantBreakerState->isOpen;
        }
        /** @var Process[] $runningProcesses by tenant id (method-local) */
        $runningProcesses = [];
        $driveTenantsById = [];
        while ($tenantsToProbe !== [] || $runningProcesses !== []) {
            while ($tenantsToProbe !== [] && count($runningProcesses) < $parallel) {
                $driveTenant = array_shift($tenantsToProbe);
                $process = $this->createProbeProcess($driveTenant);
                $process->start();
                $runningProcesses[$driveTenant->id] = $process;
                $driveTenantsById[$driveTenant->id] = $driveTenant;
            }
            foreach ($runningProcesses as $tenantId => $process) {
                $isTimedOut = false;
                try {
                    $process->checkTimeout();
                } catch (Throwable) {
                    $isTimedOut = true;
                }
                if ($process->isRunning() && !$isTimedOut) {
                    continue;
                }
                unset($runningProcesses[$tenantId]);
                $exitCode = $isTimedOut ? null : $process->getExitCode();
                $isSuccessful = $exitCode === Command::SUCCESS || $exitCode === self::EXIT_CODE_READ_ONLY;
                if (!($isHalfOpenProbeByTenantId[$tenantId] ?? false)) {
                    // the hints of a tenant whose breaker is closed: a failure here never opens it (only the tenant's
                    // calls, fetches and acks do); it costs the hints of one round
                    $output->writeln(sprintf('tenant %s: hints %s', $tenantId, $isSuccessful ? 'ok' : ($isTimedOut ? 'deadline' : 'failed')));
                    continue;
                }
                try {
                    $driveTenantBreakerState = $driveTenantBreakerService->recordProbe($driveTenantsById[$tenantId], $isSuccessful, $exitCode === Command::SUCCESS);
                    $output->writeln(sprintf('tenant %s: %s%s', $tenantId, $isSuccessful ? ($exitCode === self::EXIT_CODE_READ_ONLY ? 'ok, read-only (backoff kept)' : 'ok') : ($isTimedOut ? 'deadline' : 'failed'), $driveTenantBreakerState->isOpen ? ' (breaker open)' : ''));
                } catch (Throwable $throwable) {
                    // one tenant's bookkeeping never ends the loop: the other tenants' breakers still close
                    $output->writeln(sprintf('<error>tenant %s: the probe result was not recorded (%s)</error>', $tenantId, $throwable::class));
                }
            }
            usleep(50000);
        }
    }

    /** The subprocess of one tenant's probe, killed at its deadline (an argument array, no shell) */
    protected function createProbeProcess(DriveTenant $driveTenant): Process
    {
        $process = new Process([PHP_BINARY, (string)($_SERVER['argv'][0] ?? 'bin/console'), self::COMMAND_NAME, '--' . self::OPTION_PROBE_TENANT . '=' . $driveTenant->id]);
        $process->setTimeout(self::PROBE_DEADLINE_SECONDS);
        return $process;
    }

    /**
     * The subprocess: enters the tenant (identity check), asks its database, sets the work hints of its waiting jobs.
     * Exit 0 = reachable and takes writes; {@see EXIT_CODE_READ_ONLY} = answers, but read-only (a standby, or
     * `default_transaction_read_only`): its breaker closes, its backoff stays.
     */
    protected function probeTenantInThisProcess(string $tenantId, OutputInterface $output): int
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenant = $driveTenantContextService->getRegistry()->findServedTenant($tenantId);
        if ($driveTenant === null) {
            return Command::FAILURE;
        }
        try {
            $driveTenantContextService->enterTenant($driveTenant);
            $connection = EntityManagerFactory::getInstance()->getConnection();
            $isWritable = (bool)$connection->fetchOne("SELECT NOT pg_catalog.pg_is_in_recovery() AND pg_catalog.current_setting('transaction_read_only') = 'off'");
            // waiting rows and delivered rows never acknowledged (due again after the redeliver timeout): one-row index
            // lookups per queue, never a scan of a long queue (the probe has a deadline)
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            foreach (DriveDoctrineTransportFactory::QUEUE_NAMES as $queueName) {
                if ($queueName === DriveDoctrineTransportFactory::FAILED_QUEUE_NAME) {
                    continue;
                }
                $nextDueAt = DriveDoctrineConnection::findNextDueAtOfQueue($connection, DriveDoctrineTransportFactory::TABLE_NAME, $queueName, DriveDoctrineTransportFactory::DEFAULT_REDELIVER_TIMEOUT_SECONDS);
                if ($nextDueAt !== null) {
                    $driveControlStoreService->noteTenantQueueWork($queueName, $nextDueAt);
                }
            }
            $driveTenantContextService->leaveTenant();
            return $isWritable ? Command::SUCCESS : self::EXIT_CODE_READ_ONLY;
        } catch (Throwable $throwable) {
            $driveTenantContextService->abandonTenant();
            $output->writeln($throwable::class);
            return Command::FAILURE;
        }
    }

    protected function getDriveTenantBreakerService(): DriveTenantBreakerService
    {
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        return $driveTenantBreakerService;
    }
}

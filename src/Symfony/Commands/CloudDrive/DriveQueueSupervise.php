<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The supervisor of one drive queue consumer (docs/operations.md › Job queue): a parent that starts
 * `messenger:consume <transport>` as its child, reads the child's phases (FETCH, HANDLE, ACK) with their deadlines
 * from a pipe and kills the child (TERM, then KILL after {@see KILL_GRACE_SECONDS}) when one passes — a handler that
 * hangs, a fetch stuck on a paused database. A kill in the ACK phase closes the lease ACK_KILLED (no death of the job:
 * the row comes back after redeliver_timeout); a kill or death in HANDLE leaves the lease open, and the next child
 * records it as a death of the job (three deaths move it to drive_failed).
 *
 * The child gets a scratch directory of its own as TMPDIR, emptied after every job and before every restart. A child
 * that ends is restarted after a backoff (1 s, doubling per quick end up to `queue.restartBackoffMaxSeconds`, reset
 * after a child ran `queue.restartBackoffResetSeconds`); a child that ended cleanly (time or message limit) restarts at
 * once. The supervisor writes a heartbeat to the control store every `queue.heartbeatSeconds`. TERM, INT and QUIT are
 * passed to the child; the supervisor ends when the child has ended.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Runs one drive queue consumer under a supervisor that enforces phase deadlines and restarts it')]
class DriveQueueSupervise extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:supervise';

    /** The descriptor of the phase pipe in the child */
    public const int PHASE_DESCRIPTOR = 3;

    public const int KILL_GRACE_SECONDS = 5;

    public const int POLL_MICROSECONDS = 200000;

    public const string DEFAULT_SCRATCH_ROOT = '/tmp/drive-consumers';

    protected bool $isStopRequested = false;

    protected int $forwardedSignal = 0;

    protected function configure(): void
    {
        $this
            ->addArgument('transport', InputArgument::REQUIRED, 'The drive transport (' . implode(', ', array_slice(DriveDoctrineTransportFactory::QUEUE_NAMES, 0, -1)) . ')')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Messages per child (messenger:consume --limit)', '50')
            ->addOption('timeLimit', null, InputOption::VALUE_REQUIRED, 'Seconds per child (messenger:consume --time-limit)', '3600')
            ->addOption('memoryLimit', null, InputOption::VALUE_REQUIRED, 'Memory per child (messenger:consume --memory-limit)', '512M')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Seconds between polls (messenger:consume --sleep)', '1')
            ->addOption('consumerId', null, InputOption::VALUE_REQUIRED, 'The consumer id (default <host>:<transport>)')
            ->addOption('scratchRoot', null, InputOption::VALUE_REQUIRED, 'The directory of the consumers\' scratch directories', self::DEFAULT_SCRATCH_ROOT)
            ->addOption('maxRestarts', null, InputOption::VALUE_REQUIRED, 'End after this many child starts (0 = never; tests)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $transportName = (string)$input->getArgument('transport');
        if (!in_array($transportName, DriveDoctrineTransportFactory::QUEUE_NAMES, true) || $transportName === DriveDoctrineTransportFactory::FAILED_QUEUE_NAME) {
            $output->writeln('<error>Not a drive transport: ' . $transportName . '</error>');
            return Command::INVALID;
        }
        $consumerId = (string)($input->getOption('consumerId') ?: ((gethostname() ?: 'host') . ':' . $transportName));
        if (preg_match('/^[A-Za-z0-9_.:\-]{1,200}$/', $consumerId) !== 1) {
            $output->writeln('<error>The consumer id holds letters, digits and _ . : - only.</error>');
            return Command::INVALID;
        }
        $scratchDirectory = rtrim((string)$input->getOption('scratchRoot'), '/') . '/' . preg_replace('/[^A-Za-z0-9_.\-]/', '_', $consumerId);
        if (!is_dir($scratchDirectory) && !@mkdir($scratchDirectory, 0700, true) && !is_dir($scratchDirectory)) {
            $output->writeln('<error>Cannot create the scratch directory ' . $scratchDirectory . '</error>');
            return Command::FAILURE;
        }
        $this->installSignalHandlers();
        $driveQueueSettings = DriveQueueSettings::fromConfig();
        $maxRestarts = max(0, (int)$input->getOption('maxRestarts'));
        $backoffSeconds = 1;
        $childStarts = 0;
        while (!$this->isStopRequested) {
            DriveQueueConsumerService::emptyDirectory($scratchDirectory);
            $childStarts++;
            $childStartedAt = time();
            $childOutcome = $this->runChild($input, $output, $transportName, $consumerId, $scratchDirectory, $driveQueueSettings);
            if ($this->isStopRequested || ($maxRestarts > 0 && $childStarts >= $maxRestarts)) {
                break;
            }
            if ($childOutcome === 0) {
                $backoffSeconds = 1;
                continue;
            }
            if (time() - $childStartedAt >= $driveQueueSettings->restartBackoffResetSeconds) {
                $backoffSeconds = 1;
            }
            $output->writeln(sprintf('<comment>consumer %s ended (%d); restart in %d s</comment>', $consumerId, $childOutcome, $backoffSeconds));
            $this->sleepUnlessStopped($backoffSeconds);
            $backoffSeconds = min($driveQueueSettings->restartBackoffMaxSeconds, $backoffSeconds * 2);
        }
        DriveQueueConsumerService::emptyDirectory($scratchDirectory);
        return Command::SUCCESS;
    }

    /**
     * Runs one child until it ends or is killed at a deadline.
     *
     * @return int the child's exit code; -1 when the supervisor killed it
     */
    protected function runChild(InputInterface $input, OutputInterface $output, string $transportName, string $consumerId, string $scratchDirectory, DriveQueueSettings $driveQueueSettings): int
    {
        $command = $this->buildChildCommand($input, $transportName);
        $environment = getenv();
        // values a dotenv loader put into $_ENV only (development); the process environment wins
        foreach ($_ENV as $variableName => $value) {
            if (is_string($variableName) && is_string($value)) {
                $environment[$variableName] ??= $value;
            }
        }
        $environment[DriveQueueConsumerService::CONSUMER_ID_ENV] = $consumerId;
        $environment[DriveQueueConsumerService::PHASE_DESCRIPTOR_ENV] = (string)self::PHASE_DESCRIPTOR;
        $environment[DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV] = $scratchDirectory;
        $environment['TMPDIR'] = $scratchDirectory;
        $pipes = [];
        $childProcess = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR, self::PHASE_DESCRIPTOR => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($childProcess)) {
            $output->writeln('<error>The consumer could not be started.</error>');
            return 1;
        }
        $phaseStream = $pipes[self::PHASE_DESCRIPTOR];
        stream_set_blocking($phaseStream, false);
        $childProcessId = (int)(proc_get_status($childProcess)['pid'] ?? 0);
        $phase = DriveQueueConsumerService::PHASE_FETCH;
        $leaseId = null;
        $phaseDeadline = time() + $driveQueueSettings->fetchDeadlineSeconds + 30;
        $lastHeartbeatAt = 0;
        $pendingPhaseText = '';
        $exitCode = null;
        while (true) {
            $readChunk = @fread($phaseStream, 8192);
            if (is_string($readChunk) && $readChunk !== '') {
                $pendingPhaseText .= $readChunk;
                while (($lineEnd = strpos($pendingPhaseText, "\n")) !== false) {
                    $phaseLine = substr($pendingPhaseText, 0, $lineEnd);
                    $pendingPhaseText = substr($pendingPhaseText, $lineEnd + 1);
                    $driveQueuePhaseReport = DriveQueuePhaseReport::fromLine($phaseLine);
                    if ($driveQueuePhaseReport !== null) {
                        $phase = $driveQueuePhaseReport->phase;
                        $leaseId = $driveQueuePhaseReport->leaseId;
                        $phaseDeadline = $driveQueuePhaseReport->deadline;
                    }
                }
                if (strlen($pendingPhaseText) > 4096) {
                    $pendingPhaseText = '';
                }
            }
            $childStatus = proc_get_status($childProcess);
            if (!$childStatus['running']) {
                $exitCode = $childStatus['signaled'] ? 128 + (int)$childStatus['termsig'] : (int)$childStatus['exitcode'];
                break;
            }
            if ($this->forwardedSignal !== 0) {
                @posix_kill($childProcessId, $this->forwardedSignal);
                $this->forwardedSignal = 0;
            }
            if (time() - $lastHeartbeatAt >= $driveQueueSettings->heartbeatSeconds) {
                $lastHeartbeatAt = time();
                $this->writeHeartbeat($consumerId, $transportName, $childProcessId, $phase);
            }
            if (!$this->isStopRequested && time() > $phaseDeadline) {
                $this->killChildAtDeadline($output, $childProcess, $childProcessId, $consumerId, $transportName, $phase, $leaseId);
                $exitCode = -1;
                break;
            }
            usleep(self::POLL_MICROSECONDS);
        }
        @fclose($phaseStream);
        proc_close($childProcess);
        return $exitCode;
    }

    /**
     * The child: `messenger:consume <transport>` of this console with the limits of the options.
     *
     * @return string[]
     */
    protected function buildChildCommand(InputInterface $input, string $transportName): array
    {
        return [
            PHP_BINARY,
            $this->findConsolePath(),
            'messenger:consume',
            $transportName,
            '--no-debug',
            '--limit=' . max(1, (int)$input->getOption('limit')),
            '--time-limit=' . max(1, (int)$input->getOption('timeLimit')),
            '--memory-limit=' . (string)$input->getOption('memoryLimit'),
            '--sleep=' . max(0.0, (float)$input->getOption('sleep')),
        ];
    }

    /**
     * @param resource $childProcess
     */
    protected function killChildAtDeadline(OutputInterface $output, mixed $childProcess, int $childProcessId, string $consumerId, string $transportName, string $phase, ?string $leaseId): void
    {
        $output->writeln(sprintf('<error>consumer %s: %s deadline passed; the child %d is killed</error>', $consumerId, $phase, $childProcessId));
        @posix_kill($childProcessId, SIGTERM);
        $killDeadline = time() + self::KILL_GRACE_SECONDS;
        while (proc_get_status($childProcess)['running'] && time() < $killDeadline) {
            usleep(self::POLL_MICROSECONDS);
        }
        if (proc_get_status($childProcess)['running']) {
            @posix_kill($childProcessId, SIGKILL);
            while (proc_get_status($childProcess)['running']) {
                usleep(50000);
            }
        }
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $driveControlStoreService->recordKill($consumerId, $transportName, $phase, $leaseId, $phase . ' deadline passed');
            if ($leaseId !== null && $phase === DriveQueueConsumerService::PHASE_ACK) {
                // the handler finished: no death of the job, the row comes back after redeliver_timeout
                $driveControlStoreService->closeLease($leaseId, DriveQueueLease::OUTCOME_ACK_KILLED);
            }
        } catch (Throwable $throwable) {
            $output->writeln('<error>The kill could not be recorded: ' . $throwable->getMessage() . '</error>');
        }
    }

    protected function writeHeartbeat(string $consumerId, string $transportName, int $childProcessId, string $phase): void
    {
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $driveControlStoreService->writeHeartbeat($consumerId, $transportName, $childProcessId, $phase);
        } catch (Throwable) {
            // the control store is down: the next heartbeat tries again, the child is not affected
        }
    }

    protected function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, function (int $receivedSignal): void {
                $this->isStopRequested = true;
                // Messenger stops after the message in hand on TERM / INT / QUIT
                $this->forwardedSignal = $receivedSignal;
            });
        }
    }

    protected function sleepUnlessStopped(int $seconds): void
    {
        $wakeAt = microtime(true) + $seconds;
        while (!$this->isStopRequested && microtime(true) < $wakeAt) {
            usleep(self::POLL_MICROSECONDS);
        }
    }

    protected function findConsolePath(): string
    {
        $scriptPath = (string)($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['argv'][0] ?? '');
        return $scriptPath !== '' && is_file($scriptPath) ? (string)realpath($scriptPath) : 'app/bin/console';
    }
}

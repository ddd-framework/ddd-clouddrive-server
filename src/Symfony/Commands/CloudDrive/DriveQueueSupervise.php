<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueControlEventFile;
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
 * **Terminal events are never lost.** A kill is first appended to the consumer's control event file
 * ({@see DriveQueueControlEventFile}, `<scratchRoot>/<consumer>.control-events`: a local write, no database) and only
 * then handed on. The control agent applies the file; the next child applies what is still pending **before** it
 * counts its predecessor's deaths, and fetches nothing while it cannot. An ACK kill therefore always closes ACK_KILLED,
 * however late the agent is.
 *
 * The child gets a scratch directory of its own as TMPDIR, emptied after every job and before every restart. A child
 * that ends is restarted after a backoff (1 s, doubling per quick end up to `queue.restartBackoffMaxSeconds`, reset
 * after a child ran `queue.restartBackoffResetSeconds`); a child that ended cleanly (time or message limit) restarts at
 * once. TERM, INT and QUIT are passed to the child; the supervisor ends when the child has ended.
 *
 * **No database I/O in the deadline loop.** Heartbeats (every `queue.heartbeatSeconds`) go to a control agent: this
 * command started again with `--controlAgent` as a second child, fed one JSON line per record through a non-blocking
 * pipe; a kill sends it a nudge to apply the event file (it also applies it every {@see CONTROL_AGENT_POLL_SECONDS}).
 * A control store that stalls blocks the agent, never the deadlines: the pipe fills and heartbeats are dropped (they
 * go stale, which the reaper reads as a gone consumer); the agent's statements end after
 * {@see DriveControlStoreService::STATEMENT_TIMEOUT_MILLISECONDS}, and an agent that leaves an event pending for
 * {@see CONTROL_AGENT_STALL_SECONDS} is killed and started again (the events stay in the file). An agent that ended is
 * started again at the next record.
 *
 * **Death log.** The child's standard error passes through the supervisor (to its own, unchanged) and its last
 * {@see STDERR_TAIL_BYTES} since the child's last FETCH are kept (the job it died on, not its whole life). A child
 * that ends with another code than 0, or by a signal, is logged at WARNING level (`drive queue consumer died`): exit
 * code, signal, the cause ({@see classifyChildDeath()}: a decoder time limit,
 * a signal such as the OOM killer's, a PHP fatal error, …), the phase and lease it was in, the job it handled (the
 * child's `JOB` line: message class and ids) and the tail of its standard error. A kill at a deadline is logged the
 * same way with the deadline that fired (`DEADLINE_FETCH`, `DEADLINE_HANDLE`, `DEADLINE_ACK`).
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

    /** Seconds the supervisor waits at its end for the control agent to write what it was sent */
    public const int CONTROL_AGENT_DRAIN_SECONDS = 10;

    public const string CONTROL_OPERATION_HEARTBEAT = 'heartbeat';

    /** A nudge: apply the control event file now */
    public const string CONTROL_OPERATION_APPLY_EVENTS = 'applyEvents';

    /** Seconds between the agent's own reads of the control event file */
    public const int CONTROL_AGENT_POLL_SECONDS = 2;

    /** Seconds an event may stay pending before the supervisor replaces its agent */
    public const int CONTROL_AGENT_STALL_SECONDS = 30;

    /** Seconds between the supervisor's checks of the control event file */
    public const int CONTROL_AGENT_CHECK_SECONDS = 5;

    /** Bytes of the child's standard error kept for its death log line */
    public const int STDERR_TAIL_BYTES = 4096;

    /** Characters of the standard error's tail in the death log line */
    public const int STDERR_TAIL_LOG_CHARACTERS = 1500;

    /** sysexits EX_SOFTWARE: the consumer ended itself before an ack (DriveQueueWorkerSubscriber) */
    public const int EXIT_CODE_CONSUMER_ENDED = 70;

    /** Causes of a child's end in its death log line ({@see classifyChildDeath()}) */
    public const string DEATH_CAUSE_DECODER_TIME_LIMIT = 'DECODER_TIME_LIMIT';

    public const string DEATH_CAUSE_KILLED = 'KILLED';

    public const string DEATH_CAUSE_SIGNAL = 'SIGNAL';

    public const string DEATH_CAUSE_PHP_FATAL = 'PHP_FATAL';

    public const string DEATH_CAUSE_CONSUMER_ENDED = 'CONSUMER_ENDED';

    public const string DEATH_CAUSE_EXIT = 'EXIT';

    /** The prefix of the cause of a kill at a passed deadline (`DEADLINE_<phase>`) */
    public const string DEATH_CAUSE_DEADLINE_PREFIX = 'DEADLINE_';

    /** @var resource|null the control agent's process */
    protected mixed $controlAgentProcess = null;

    /** @var resource|null the write end of the control agent's input */
    protected mixed $controlAgentInput = null;

    protected ?InputInterface $supervisorInput = null;

    protected ?DriveQueueControlEventFile $driveQueueControlEventFile = null;

    /** Unix seconds the running control agent was started */
    protected int $controlAgentStartedAt = 0;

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
            ->addOption('maxRestarts', null, InputOption::VALUE_REQUIRED, 'End after this many child starts (0 = never; tests)', '0')
            ->addOption('controlAgent', null, InputOption::VALUE_NONE, 'Internal: run as the supervisor\'s control agent (reads control records from standard input)');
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
        if ((bool)$input->getOption('controlAgent')) {
            return $this->runControlAgent($consumerId, DriveQueueControlEventFile::forScratchDirectory($scratchDirectory));
        }
        $this->supervisorInput = $input;
        $this->driveQueueControlEventFile = DriveQueueControlEventFile::forScratchDirectory($scratchDirectory);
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
        $this->stopControlAgent();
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
        $environment = $this->buildProcessEnvironment();
        $environment[DriveQueueConsumerService::CONSUMER_ID_ENV] = $consumerId;
        $environment[DriveQueueConsumerService::PHASE_DESCRIPTOR_ENV] = (string)self::PHASE_DESCRIPTOR;
        $environment[DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV] = $scratchDirectory;
        $environment['TMPDIR'] = $scratchDirectory;
        $pipes = [];
        $childProcess = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => ['pipe', 'w'], self::PHASE_DESCRIPTOR => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($childProcess)) {
            $output->writeln('<error>The consumer could not be started.</error>');
            return 1;
        }
        $phaseStream = $pipes[self::PHASE_DESCRIPTOR];
        stream_set_blocking($phaseStream, false);
        $stderrStream = $pipes[2];
        stream_set_blocking($stderrStream, false);
        $stderrTail = '';
        $jobDescription = null;
        $childStatus = [];
        $childProcessId = (int)(proc_get_status($childProcess)['pid'] ?? 0);
        $phase = DriveQueueConsumerService::PHASE_FETCH;
        $leaseId = null;
        $isPlatformTime = false;
        $phaseDeadline = time() + $driveQueueSettings->fetchDeadlineSeconds + 30;
        $lastHeartbeatAt = 0;
        $lastControlAgentCheckAt = time();
        $pendingPhaseText = '';
        $exitCode = null;
        while (true) {
            $readChunk = @fread($phaseStream, 8192);
            if (is_string($readChunk) && $readChunk !== '') {
                $pendingPhaseText .= $readChunk;
                while (($lineEnd = strpos($pendingPhaseText, "\n")) !== false) {
                    $phaseLine = substr($pendingPhaseText, 0, $lineEnd);
                    $pendingPhaseText = substr($pendingPhaseText, $lineEnd + 1);
                    if (str_starts_with($phaseLine, DriveQueueConsumerService::JOB_LINE_MARK . ' ')) {
                        $jobDescription = static::sanitizeLogText(substr($phaseLine, strlen(DriveQueueConsumerService::JOB_LINE_MARK) + 1), 300);
                        continue;
                    }
                    $driveQueuePhaseReport = DriveQueuePhaseReport::fromLine($phaseLine);
                    if ($driveQueuePhaseReport !== null) {
                        if ($driveQueuePhaseReport->phase === DriveQueueConsumerService::PHASE_FETCH) {
                            // a new fetch: what the child wrote before belongs to the jobs before (passed on, not kept)
                            $jobDescription = null;
                            $this->forwardChildStderr($stderrStream, '');
                            $stderrTail = '';
                        }
                        $phase = $driveQueuePhaseReport->phase;
                        $leaseId = $driveQueuePhaseReport->leaseId;
                        $isPlatformTime = $driveQueuePhaseReport->isPlatformTime;
                        $phaseDeadline = $driveQueuePhaseReport->deadline;
                    }
                }
                if (strlen($pendingPhaseText) > 4096) {
                    $pendingPhaseText = '';
                }
            }
            $stderrTail = $this->forwardChildStderr($stderrStream, $stderrTail);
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
                $this->sendToControlAgent(['operation' => self::CONTROL_OPERATION_HEARTBEAT, 'queue' => $transportName, 'childProcessId' => $childProcessId, 'phase' => $phase]);
            }
            if (time() - $lastControlAgentCheckAt >= self::CONTROL_AGENT_CHECK_SECONDS) {
                $lastControlAgentCheckAt = time();
                $this->restartControlAgentWhenStalled(time());
            }
            if (!$this->isStopRequested && time() > $phaseDeadline) {
                $this->logChildDeath($output, $consumerId, $transportName, -1, 0, self::DEATH_CAUSE_DEADLINE_PREFIX . $phase, $phase, $leaseId, $jobDescription, $this->forwardChildStderr($stderrStream, $stderrTail));
                $this->killChildAtDeadline($output, $childProcess, $childProcessId, $consumerId, $transportName, $phase, $leaseId, $isPlatformTime);
                $exitCode = -1;
                break;
            }
            usleep(self::POLL_MICROSECONDS);
        }
        if ($exitCode !== -1) {
            // what the child wrote last, up to its end
            for ($drainRound = 0; $drainRound < 20 && !feof($stderrStream); $drainRound++) {
                $tailBefore = $stderrTail;
                $stderrTail = $this->forwardChildStderr($stderrStream, $stderrTail);
                if ($tailBefore === $stderrTail) {
                    usleep(10000);
                }
            }
            if ($exitCode !== 0) {
                $isSignaled = (bool)($childStatus['signaled'] ?? false);
                $signal = $isSignaled ? (int)($childStatus['termsig'] ?? 0) : 0;
                $this->logChildDeath($output, $consumerId, $transportName, $isSignaled ? -1 : $exitCode, $signal, static::classifyChildDeath($isSignaled ? -1 : $exitCode, $signal, $stderrTail), $phase, $leaseId, $jobDescription, $stderrTail);
            }
        }
        @fclose($phaseStream);
        @fclose($stderrStream);
        proc_close($childProcess);
        return $exitCode;
    }

    /**
     * Passes what the child wrote to its standard error on to the supervisor's (non-blocking) and answers the tail
     * kept: the last {@see STDERR_TAIL_BYTES}
     *
     * @param resource $stderrStream
     */
    protected function forwardChildStderr(mixed $stderrStream, string $stderrTail): string
    {
        for ($readRound = 0; $readRound < 16; $readRound++) {
            $readChunk = @fread($stderrStream, 8192);
            if (!is_string($readChunk) || $readChunk === '') {
                break;
            }
            @fwrite(STDERR, $readChunk);
            $stderrTail = substr($stderrTail . $readChunk, -self::STDERR_TAIL_BYTES);
        }
        return $stderrTail;
    }

    /**
     * The cause of a child's end for its death log line: an ImageMagick time limit (ImageMagick 6 ends the whole process
     * with `time limit exceeded`; the image sets none since 3.7.2, an older image or a host `policy.xml` may), a kill (SIGKILL: the kernel's OOM killer, the sandbox's or container's memory
     * limit), another signal (a crash such as SIGSEGV), a PHP fatal error, the consumer ending itself before an ack, or
     * another exit code
     *
     * @param int $exitCode -1 when a signal ended it
     */
    public static function classifyChildDeath(int $exitCode, int $signal, string $stderrTail): string
    {
        if (stripos($stderrTail, 'time limit exceeded') !== false) {
            return self::DEATH_CAUSE_DECODER_TIME_LIMIT;
        }
        if ($signal === SIGKILL) {
            return self::DEATH_CAUSE_KILLED;
        }
        if ($signal > 0) {
            return self::DEATH_CAUSE_SIGNAL;
        }
        if (preg_match('/PHP Fatal error|Allowed memory size|Maximum execution time/i', $stderrTail) === 1) {
            return self::DEATH_CAUSE_PHP_FATAL;
        }
        if ($exitCode === self::EXIT_CODE_CONSUMER_ENDED) {
            return self::DEATH_CAUSE_CONSUMER_ENDED;
        }
        return self::DEATH_CAUSE_EXIT;
    }

    /**
     * Logs a child's death (WARNING, the application logger: one line of the pod log): consumer, queue, exit code, signal,
     * cause, the phase and lease it was in, the job it handled, the tail of its standard error. Never throws.
     *
     * @param int $exitCode -1 for a signal or a kill
     */
    protected function logChildDeath(OutputInterface $output, string $consumerId, string $transportName, int $exitCode, int $signal, string $cause, string $phase, ?string $leaseId, ?string $jobDescription, string $stderrTail): void
    {
        $tailText = static::sanitizeLogText($stderrTail, self::STDERR_TAIL_LOG_CHARACTERS);
        $summary = sprintf(
            'drive queue consumer died: consumer %s, queue %s, cause %s, exit code %s, signal %s, phase %s, lease %s, job %s',
            $consumerId,
            $transportName,
            $cause,
            $exitCode >= 0 ? (string)$exitCode : '-',
            $signal > 0 ? (string)$signal : '-',
            $phase,
            $leaseId ?? '-',
            $jobDescription ?? '-'
        );
        try {
            DDDService::instance()->getLogger()->warning('[CloudDrive] ' . $summary, [
                'consumer' => $consumerId,
                'queue' => $transportName,
                'cause' => $cause,
                'exitCode' => $exitCode >= 0 ? $exitCode : null,
                'signal' => $signal > 0 ? $signal : null,
                'phase' => $phase,
                'leaseId' => $leaseId,
                'job' => $jobDescription,
                'stderrTail' => $tailText,
            ]);
        } catch (Throwable) {
        }
    }

    /** Text for a log line: printable characters only, line breaks as ` | `, the last `$maxCharacters` */
    public static function sanitizeLogText(string $text, int $maxCharacters): string
    {
        $text = (string)preg_replace('/\s*[\r\n]+\s*/', ' | ', trim($text));
        $text = (string)preg_replace('/[^\x20-\x7E]/', '?', $text);
        return strlen($text) > $maxCharacters ? substr($text, -$maxCharacters) : $text;
    }

    /**
     * The environment of the child and the control agent: the process environment, plus values a dotenv loader put into
     * `$_ENV` only (development); the process environment wins.
     *
     * @return array<string, string>
     */
    protected function buildProcessEnvironment(): array
    {
        $environment = getenv();
        foreach ($_ENV as $variableName => $value) {
            if (is_string($variableName) && is_string($value)) {
                $environment[$variableName] ??= $value;
            }
        }
        return $environment;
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
    protected function killChildAtDeadline(OutputInterface $output, mixed $childProcess, int $childProcessId, string $consumerId, string $transportName, string $phase, ?string $leaseId, bool $isPlatformTime = false): void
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
        // the event file first (local, synchronous): the agent or the next child applies it, nothing is lost
        $driveQueueControlEvent = DriveQueueControlEvent::createKill($consumerId, $transportName, $phase, $leaseId, $isPlatformTime);
        if ($this->driveQueueControlEventFile === null || !$this->driveQueueControlEventFile->append($driveQueueControlEvent)) {
            $output->writeln('<error>consumer ' . $consumerId . ': the kill could not be written to the control event file</error>');
        }
        $this->sendToControlAgent(['operation' => self::CONTROL_OPERATION_APPLY_EVENTS]);
    }

    /**
     * Replaces a control agent that left an event pending for {@see getControlAgentStallSeconds()} (stuck on the
     * control store): it is killed and started again, the events stay in the file. True when it was replaced. Reads
     * only the local event file.
     */
    public function restartControlAgentWhenStalled(int $now): bool
    {
        if ($this->driveQueueControlEventFile === null || $now - $this->controlAgentStartedAt < $this->getControlAgentStallSeconds()) {
            return false;
        }
        foreach ($this->driveQueueControlEventFile->readEvents()->getElements() as $driveQueueControlEvent) {
            if ($driveQueueControlEvent->occurredAt <= $now - $this->getControlAgentStallSeconds()) {
                $this->stopControlAgent(0);
                return $this->startControlAgent();
            }
        }
        return false;
    }

    protected function getControlAgentStallSeconds(): int
    {
        return self::CONTROL_AGENT_STALL_SECONDS;
    }

    /**
     * Hands one control record to the control agent without ever blocking: a line below PIPE_BUF is written whole or
     * not at all; a full pipe (an agent stuck on the database) drops the record.
     *
     * @param array<string, int|string|null> $controlRecord
     */
    protected function sendToControlAgent(array $controlRecord): bool
    {
        if (!$this->isControlAgentRunning() && !$this->startControlAgent()) {
            return false;
        }
        $line = json_encode($controlRecord, JSON_UNESCAPED_SLASHES) . "\n";
        return @fwrite($this->controlAgentInput, $line) === strlen($line);
    }

    protected function isControlAgentRunning(): bool
    {
        return is_resource($this->controlAgentProcess) && (bool)(proc_get_status($this->controlAgentProcess)['running'] ?? false);
    }

    protected function startControlAgent(): bool
    {
        $this->stopControlAgent(0);
        if ($this->supervisorInput === null) {
            return false;
        }
        $pipes = [];
        $controlAgentProcess = proc_open($this->buildControlAgentCommand($this->supervisorInput), [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, null, $this->buildProcessEnvironment());
        if (!is_resource($controlAgentProcess)) {
            return false;
        }
        stream_set_blocking($pipes[0], false);
        $this->controlAgentProcess = $controlAgentProcess;
        $this->controlAgentInput = $pipes[0];
        $this->controlAgentStartedAt = time();
        return true;
    }

    /**
     * Closes the agent's input and waits up to `$drainSeconds` for it to write what it holds; then ends it.
     */
    protected function stopControlAgent(int $drainSeconds = self::CONTROL_AGENT_DRAIN_SECONDS): void
    {
        if (is_resource($this->controlAgentInput)) {
            @fclose($this->controlAgentInput);
        }
        $this->controlAgentInput = null;
        if (!is_resource($this->controlAgentProcess)) {
            $this->controlAgentProcess = null;
            return;
        }
        $drainDeadline = microtime(true) + $drainSeconds;
        while ($this->isControlAgentRunning() && microtime(true) < $drainDeadline) {
            usleep(50000);
        }
        if ($this->isControlAgentRunning()) {
            proc_terminate($this->controlAgentProcess, SIGKILL);
        }
        proc_close($this->controlAgentProcess);
        $this->controlAgentProcess = null;
    }

    /**
     * The control agent: this console's supervise command with `--controlAgent`, same transport and consumer id.
     *
     * @return string[]
     */
    protected function buildControlAgentCommand(InputInterface $input): array
    {
        return [
            PHP_BINARY,
            $this->findConsolePath(),
            self::COMMAND_NAME,
            (string)$input->getArgument('transport'),
            '--controlAgent',
            '--consumerId=' . (string)($input->getOption('consumerId') ?: ((gethostname() ?: 'host') . ':' . $input->getArgument('transport'))),
            '--scratchRoot=' . (string)$input->getOption('scratchRoot'),
            '--no-debug',
        ];
    }

    /**
     * The agent's loop: heartbeats from standard input (one JSON line each; one that fails is dropped), the consumer's
     * control event file applied at every nudge and every {@see CONTROL_AGENT_POLL_SECONDS} (an event that fails stays
     * in the file). Ends at the end of its input, after a last pass over the file.
     */
    protected function runControlAgent(string $consumerId, DriveQueueControlEventFile $driveQueueControlEventFile): int
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        $pendingInput = '';
        $isInputOpen = true;
        $lastEventPassAt = 0;
        while ($isInputOpen) {
            $readStreams = [STDIN];
            $writeStreams = $exceptStreams = null;
            $isApplyRequested = false;
            if (@stream_select($readStreams, $writeStreams, $exceptStreams, self::CONTROL_AGENT_POLL_SECONDS) > 0) {
                $readChunk = fread(STDIN, 8192);
                if ($readChunk === false || ($readChunk === '' && feof(STDIN))) {
                    $isInputOpen = false;
                } else {
                    $pendingInput .= $readChunk;
                }
            }
            while (($lineEnd = strpos($pendingInput, "\n")) !== false) {
                $controlRecord = json_decode(substr($pendingInput, 0, $lineEnd), true);
                $pendingInput = substr($pendingInput, $lineEnd + 1);
                if (!is_array($controlRecord)) {
                    continue;
                }
                if (($controlRecord['operation'] ?? null) === self::CONTROL_OPERATION_APPLY_EVENTS) {
                    $isApplyRequested = true;
                } elseif (($controlRecord['operation'] ?? null) === self::CONTROL_OPERATION_HEARTBEAT && is_string($controlRecord['queue'] ?? null) && is_string($controlRecord['phase'] ?? null)) {
                    try {
                        $driveControlStoreService->writeHeartbeat($consumerId, $controlRecord['queue'], is_int($controlRecord['childProcessId'] ?? null) ? $controlRecord['childProcessId'] : null, $controlRecord['phase']);
                    } catch (Throwable) {
                        $driveControlStoreService->resetConnection();
                        $driveControlStoreService->forgetAvailability();
                    }
                }
            }
            if (strlen($pendingInput) > 65536) {
                $pendingInput = '';
            }
            if ($isApplyRequested || !$isInputOpen || time() - $lastEventPassAt >= self::CONTROL_AGENT_POLL_SECONDS) {
                $lastEventPassAt = time();
                if (is_file($driveQueueControlEventFile->path) && filesize($driveQueueControlEventFile->path) > 0) {
                    $driveControlStoreService->applyControlEventsOfFile($driveQueueControlEventFile);
                }
            }
        }
        return Command::SUCCESS;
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

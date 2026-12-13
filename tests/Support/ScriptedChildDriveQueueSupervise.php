<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The supervisor with a scripted child instead of `messenger:consume`: the child writes the given phase lines to the
 * phase pipe (a line `STDERR <text>` goes to its standard error at that point instead) and the given text to its
 * standard error, then sleeps (a hanging handler) or exits with the given code.
 * The death log lines it writes are recorded. Its control agent is the reference
 * kernel's console, or a process that never reads its input (`$isControlAgentStalled`, or the first
 * `$stalledControlAgentStarts` agents: a control store that hangs).
 */
class ScriptedChildDriveQueueSupervise extends AppConsoleDriveQueueSupervise
{
    public bool $isControlAgentStalled = false;

    /** The first this many control agents stall (later ones are the real agent) */
    public int $stalledControlAgentStarts = 0;

    public int $controlAgentStallSeconds = self::CONTROL_AGENT_STALL_SECONDS;

    public int $controlAgentStarts = 0;

    /** @var string[] */
    public array $phaseLines = [];

    public int $childSleepSeconds = 30;

    public int $childExitCode = 0;

    /** What the child writes to its standard error */
    public string $childStderr = '';

    /** @var array<int, array<string, mixed>> the deaths logged: cause, exit code, signal, phase, lease, job, stderr tail */
    public array $loggedDeaths = [];

    protected function logChildDeath(OutputInterface $output, string $consumerId, string $transportName, int $exitCode, int $signal, string $cause, string $phase, ?string $leaseId, ?string $jobDescription, string $stderrTail): void
    {
        $this->loggedDeaths[] = ['cause' => $cause, 'exitCode' => $exitCode, 'signal' => $signal, 'phase' => $phase, 'leaseId' => $leaseId, 'job' => $jobDescription, 'stderrTail' => $stderrTail];
        parent::logChildDeath($output, $consumerId, $transportName, $exitCode, $signal, $cause, $phase, $leaseId, $jobDescription, $stderrTail);
    }

    protected function buildProcessEnvironment(): array
    {
        return [...parent::buildProcessEnvironment(), 'SCRIPTED_CHILD_STDERR' => $this->childStderr];
    }

    protected function buildControlAgentCommand(InputInterface $input): array
    {
        $this->controlAgentStarts++;
        return $this->isControlAgentStalled || $this->controlAgentStarts <= $this->stalledControlAgentStarts
            ? [PHP_BINARY, '-r', 'sleep(120);']
            : parent::buildControlAgentCommand($input);
    }

    protected function getControlAgentStallSeconds(): int
    {
        return $this->controlAgentStallSeconds;
    }

    protected function buildChildCommand(InputInterface $input, string $transportName): array
    {
        $script = '$phasePipe = fopen("php://fd/" . getenv("APP_DRIVE_QUEUE_PHASE_FD"), "w");'
            . 'foreach (array_slice($argv, 3) as $phaseLine) { if (str_starts_with($phaseLine, "STDERR ")) { usleep(300000); fwrite(STDERR, substr($phaseLine, 7) . "\n"); usleep(300000); continue; } fwrite($phasePipe, $phaseLine . "\n"); fflush($phasePipe); }'
            . 'file_put_contents(getenv("TMPDIR") . "/left-by-child", "x");'
            . 'fwrite(STDERR, (string)getenv("SCRIPTED_CHILD_STDERR"));'
            . 'sleep((int)$argv[1]); exit((int)$argv[2]);';
        return [PHP_BINARY, '-r', $script, '--', (string)$this->childSleepSeconds, (string)$this->childExitCode, ...$this->phaseLines];
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use Symfony\Component\Console\Input\InputInterface;

/**
 * The supervisor with a scripted child instead of `messenger:consume`: the child writes the given phase lines to the
 * phase pipe, then sleeps (a hanging handler) or exits with the given code. Its control agent is the reference
 * kernel's console, or a process that never reads its input (`$isControlAgentStalled`: a control store that hangs).
 */
class ScriptedChildDriveQueueSupervise extends AppConsoleDriveQueueSupervise
{
    public bool $isControlAgentStalled = false;

    /** @var string[] */
    public array $phaseLines = [];

    public int $childSleepSeconds = 30;

    public int $childExitCode = 0;

    protected function buildControlAgentCommand(InputInterface $input): array
    {
        return $this->isControlAgentStalled ? [PHP_BINARY, '-r', 'sleep(120);'] : parent::buildControlAgentCommand($input);
    }

    protected function buildChildCommand(InputInterface $input, string $transportName): array
    {
        $script = '$phasePipe = fopen("php://fd/" . getenv("APP_DRIVE_QUEUE_PHASE_FD"), "w");'
            . 'foreach (array_slice($argv, 3) as $phaseLine) { fwrite($phasePipe, $phaseLine . "\n"); fflush($phasePipe); }'
            . 'file_put_contents(getenv("TMPDIR") . "/left-by-child", "x");'
            . 'sleep((int)$argv[1]); exit((int)$argv[2]);';
        return [PHP_BINARY, '-r', $script, '--', (string)$this->childSleepSeconds, (string)$this->childExitCode, ...$this->phaseLines];
    }
}

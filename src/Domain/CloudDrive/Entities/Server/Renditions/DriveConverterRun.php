<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One finished run of the converter: its exit code and output (server log only) and the isolation it ran under
 * (docs/operations.md › Converter isolation).
 */
class DriveConverterRun extends ValueObject
{
    /** The converter ran as the converter uid inside the runner; every process of that uid was killed afterwards */
    public const string ISOLATION_LEVEL_CONVERTER_UID = 'CONVERTER_UID';

    /** The converter ran as the worker's uid inside the runner (own session, subreaper, clean environment) */
    public const string ISOLATION_LEVEL_SAME_UID_RUNNER = 'SAME_UID_RUNNER';

    /** No runner: the converter ran as the worker's uid, its leftovers found by their job directory */
    public const string ISOLATION_LEVEL_SAME_UID = 'SAME_UID';

    /**
     * The converter ran in a bubblewrap sandbox of its own (fresh user, pid, ipc, mount, uts, net and cgroup
     * namespaces, no network, the job read-only, its writes in a sized tmpfs); its processes ended with the sandbox
     */
    public const string ISOLATION_LEVEL_SANDBOX = 'SANDBOX';

    public const array ISOLATION_LEVELS = [self::ISOLATION_LEVEL_CONVERTER_UID, self::ISOLATION_LEVEL_SAME_UID_RUNNER, self::ISOLATION_LEVEL_SAME_UID, self::ISOLATION_LEVEL_SANDBOX];

    /** @var int|null The exit code (null when the process did not end normally) */
    public ?int $exitCode = null;

    /** @var string Standard output and error, cut (never shown to a reader) */
    public string $output = '';

    /** @var string The full standard output (a text merge reads its result there; never shown to a reader) */
    public string $standardOutput = '';

    /**
     * @var string|null The file holding the full standard output (isolation SANDBOX: the job's result, inside its
     *     working directory, removed with it); null for the other levels
     */
    public ?string $standardOutputFilePath = null;

    /** @var string One of {@see ISOLATION_LEVELS} */
    public string $isolationLevel = self::ISOLATION_LEVEL_SAME_UID;

    /** @var int Processes of the job found and killed after the converter ended */
    public int $killedLeftoverProcessCount = 0;

    public static function create(?int $exitCode, string $output, string $isolationLevel, int $killedLeftoverProcessCount = 0): static
    {
        $driveConverterRun = new static();
        $driveConverterRun->exitCode = $exitCode;
        $driveConverterRun->output = $output;
        $driveConverterRun->isolationLevel = $isolationLevel;
        $driveConverterRun->killedLeftoverProcessCount = $killedLeftoverProcessCount;
        return $driveConverterRun;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

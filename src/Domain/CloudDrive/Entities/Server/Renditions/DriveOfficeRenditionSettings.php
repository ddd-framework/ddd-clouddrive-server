<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRenditionSettings as ClientDriveOfficeRenditionSettings;
use DDD\Infrastructure\Libs\Config;

/**
 * {@see ClientDriveOfficeRenditionSettings} read from the service's `CloudDrive.Server.settings.officeRenditions`,
 * with the converter's isolation (`isolation`, `converterRunnerBinary`, the sandbox's `sandboxScratchBytes` and
 * `sandboxSeccompProgramPath`; docs/operations.md › Converter isolation).
 */
class DriveOfficeRenditionSettings extends ClientDriveOfficeRenditionSettings
{
    /** The converter runs as the converter uid when the runner can switch to it, else as the worker's uid (a warning) */
    public const string ISOLATION_AUTO = 'auto';

    /** The converter runs as the converter uid; a conversion fails (UNAVAILABLE) when the runner cannot switch */
    public const string ISOLATION_CONVERTER_UID = 'converterUid';

    /** The converter runs as the worker's uid, inside the runner when there is one (never switches) */
    public const string ISOLATION_SAME_UID = 'sameUid';

    /**
     * The converter runs in a bubblewrap sandbox of its own per job (Core's `IsolatedProcess::createSandboxed()`): fresh
     * user, pid, ipc, mount, uts, net and cgroup namespaces, no network, the image read-only, the job's files read-only,
     * its writes in a tmpfs of `sandboxScratchBytes`; without the sandbox in this container, renditions and text merges
     * are off. Forced in multi-tenant mode.
     */
    public const string ISOLATION_SANDBOX = 'sandbox';

    public const array ISOLATIONS = [self::ISOLATION_AUTO, self::ISOLATION_CONVERTER_UID, self::ISOLATION_SAME_UID, self::ISOLATION_SANDBOX];

    /** The default size of a sandbox's tmpfs (`sandboxScratchBytes`): the profile, LibreOffice's temp files, the PDF */
    public const int DEFAULT_SANDBOX_SCRATCH_BYTES = 256 * 1024 * 1024;

    /** Where the image installs the runner (docker/converter-runner) */
    public const string DEFAULT_CONVERTER_RUNNER_BINARY = '/usr/local/libexec/clouddrive/clouddrive-converter-run';

    /** @var string How the converter is isolated from the worker: one of {@see ISOLATIONS} */
    public string $isolation = self::ISOLATION_AUTO;

    /** @var string|null The runner's absolute path; null = no runner (the converter is started directly) */
    public ?string $converterRunnerBinary = self::DEFAULT_CONVERTER_RUNNER_BINARY;

    /** @var int The largest file the converter may write (RLIMIT_FSIZE through the runner; `maxFileBytes`) */
    public int $maxFileBytes = 512 * 1024 * 1024;

    /** @var int Descriptors the converter may hold open (RLIMIT_NOFILE through the runner; `maxOpenFiles`) */
    public int $maxOpenFiles = 1024;

    /** @var int Processes of the converter's uid (RLIMIT_NPROC through the runner; `maxProcesses`) */
    public int $maxProcesses = 256;

    /**
     * @var int The size of the sandbox's tmpfs in bytes (`sandboxScratchBytes`; isolation `sandbox`): every write of
     *     the converter; in multi-tenant mode a tenant's `limits.renditionScratchBytes` replaces it
     */
    public int $sandboxScratchBytes = self::DEFAULT_SANDBOX_SCRATCH_BYTES;

    /**
     * The image's seccomp program of the sandbox (docker/sandbox-seccomp, built for the image's architecture): refuses
     * SysV shared memory, message queues and semaphores and memfd_create, which would hold memory outside a job's limits
     */
    public const string DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH = '/usr/local/lib/clouddrive/converter-sandbox.bpf';

    /**
     * @var string|null A compiled seccomp BPF program for the sandbox (`sandboxSeccompProgramPath`, absolute; default the
     *     image's {@see DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH}); null (an empty setting) = no system-call filter, refused
     *     in multi-tenant mode (docs/operations.md › Converter isolation)
     */
    public ?string $sandboxSeccompProgramPath = self::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH;

    /**
     * @var string|null Why renditions are off although they are configured on: the sandbox the isolation requires is
     *     not available in this process (set by DriveOfficeRenditionsService::getSettings()); null otherwise
     */
    public ?string $converterSandboxProblem = null;

    public static function fromConfig(): static
    {
        $renditionsConfig = DriveServerSettings::get('settings.officeRenditions');
        $driveOfficeRenditionSettings = static::fromArray(is_array($renditionsConfig) ? $renditionsConfig : []);
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            // multi-tenant: converters of tenant bytes run only in a sandbox of their own per job, whatever the
            // configuration says; without the sandbox here renditions and merges are off
            // (DriveConverterIsolationService::findSandboxProblem())
            $driveOfficeRenditionSettings->isolation = self::ISOLATION_SANDBOX;
        }
        return $driveOfficeRenditionSettings;
    }

    /**
     * @param array<string, mixed> $renditionsConfig the `officeRenditions` block (internal configuration array)
     */
    public static function fromArray(array $renditionsConfig): static
    {
        $driveOfficeRenditionSettings = parent::fromArray($renditionsConfig);
        $isolation = trim((string)($renditionsConfig['isolation'] ?? ''));
        // an unknown value is kept: the conversion refuses it instead of guessing a weaker isolation
        $driveOfficeRenditionSettings->isolation = $isolation !== '' ? $isolation : self::ISOLATION_AUTO;
        if (array_key_exists('converterRunnerBinary', $renditionsConfig)) {
            $converterRunnerBinary = trim((string)$renditionsConfig['converterRunnerBinary']);
            $driveOfficeRenditionSettings->converterRunnerBinary = $converterRunnerBinary !== '' ? $converterRunnerBinary : null;
        }
        foreach (['maxFileBytes', 'maxOpenFiles', 'maxProcesses', 'sandboxScratchBytes'] as $limitName) {
            if (is_numeric($renditionsConfig[$limitName] ?? null) && (int)$renditionsConfig[$limitName] > 0) {
                $driveOfficeRenditionSettings->{$limitName} = (int)$renditionsConfig[$limitName];
            }
        }
        if (array_key_exists('sandboxSeccompProgramPath', $renditionsConfig)) {
            $sandboxSeccompProgramPath = trim((string)($renditionsConfig['sandboxSeccompProgramPath'] ?? ''));
            $driveOfficeRenditionSettings->sandboxSeccompProgramPath = $sandboxSeccompProgramPath !== '' ? $sandboxSeccompProgramPath : null;
        }
        return $driveOfficeRenditionSettings;
    }

    /**
     * The runner's limit options (`--max-file-bytes`, `--max-open-files`, `--max-processes`)
     *
     * @return string[]
     */
    public function buildRunnerLimitArguments(): array
    {
        return ['--max-file-bytes', (string)$this->maxFileBytes, '--max-open-files', (string)$this->maxOpenFiles, '--max-processes', (string)$this->maxProcesses];
    }

    /**
     * The same limits as `prlimit` options for the sandbox (set inside it, on the converter's own process)
     *
     * @return string[]
     */
    public function buildSandboxLimitArguments(): array
    {
        return ['--fsize=' . $this->maxFileBytes, '--nofile=' . $this->maxOpenFiles, '--nproc=' . $this->maxProcesses];
    }
}

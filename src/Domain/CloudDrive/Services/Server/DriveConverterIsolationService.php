<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterIdentity;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterRun;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterSandboxRequest;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use Psr\Log\LogLevel;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Runs a converter on foreign bytes (LibreOffice of the Office renditions) away from the worker
 * (docs/operations.md › Converter isolation). The image ships the runner `clouddrive-converter-run`
 * (docker/converter-runner) with the capabilities to switch to ONE fixed converter uid, never another:
 *
 * - CONVERTER_UID: the runner switches to the converter uid (no capability left), starts the converter in a session of
 *   its own with a clean environment, kills every process the converter left (it is their subreaper), and after the run
 *   `sweep` kills every process of the converter uid in the container and checks that none is left. The converter
 *   cannot read `/proc/<worker>/environ`, trace or signal the worker, nor read another job's directory. The job
 *   directory belongs to the worker and the converter's group (mode 2770); conversions of one container run one after
 *   another (a lock file, 0600, close-on-exec), because the sweep ends every process of that uid. Under the lock, before
 *   the job directory is opened to the group, a sweep ends what a dead worker's conversion left running and the job
 *   directories it left are closed ({@see closeStaleConverterJobDirectories()}).
 * - SAME_UID_RUNNER: the runner cannot switch (the container drops SETUID / SETGID, or no_new_privs): same session,
 *   subreaper, clean-environment rules with the worker's uid. The converter's environment holds no secret, but a
 *   converter exploit can still read the worker's `/proc/<pid>/environ`.
 * - SAME_UID: no runner (a kernel of its own without the image): the converter is started directly; afterwards every
 *   process of the worker's uid whose working directory or HOME / TMPDIR lies in the job directory is killed.
 *
 * - SANDBOX (isolation `sandbox`, forced in multi-tenant mode): a bubblewrap sandbox of its own per job (Core's
 *   {@see IsolatedProcess::createSandboxed()}): fresh user, pid, ipc, mount, uts, net and cgroup namespaces (a network
 *   namespace without a route, created by Core with `unshare --net`: loopback down on runc, up under gVisor runsc release-20261102.0 (down from release-20261109.0) (its own);
 *   either way no socket to clamd, a database or the store), no capability, the image's system directories and
 *   the job's working directory read-only, nothing else of the host; every write lands in the sandbox's tmpfs of
 *   `sandboxScratchBytes` (a tenant's `limits.renditionScratchBytes`); file size, descriptors and processes are capped
 *   by `prlimit` inside it, time and address space outside it. The result leaves on standard output only, into a file
 *   of the job's working directory, at most {@see DriveConverterSandboxRequest::$maxOutputBytes}. Every process of the
 *   job ends with the sandbox's PID namespace. Without the sandbox in this container ({@see findSandboxProblem()})
 *   nothing runs: renditions are off and text merges answer NOT_MERGEABLE.
 *
 * `isolation` `auto` takes the strongest level available below SANDBOX and logs a warning once per process below
 * CONVERTER_UID; `converterUid` refuses to convert without it; `sameUid` never switches; `sandbox` refuses to convert
 * without the sandbox.
 */
class DriveConverterIsolationService extends Service
{
    /** The runner's exit code: it cannot switch to the converter identity */
    public const int RUNNER_EXIT_NO_IDENTITY = 3;

    /** The runner's exit code: processes of the converter identity are left after the sweep */
    public const int RUNNER_EXIT_SURVIVORS = 4;

    /** The runner's exit code: the runner itself failed (fork, environment, a lost parent) */
    public const int RUNNER_EXIT_FAILED = 125;

    /** The time limit of the runner's `probe` and `sweep` */
    public const int RUNNER_HELPER_TIMEOUT_SECONDS = 30;

    /** The lock file below the temp directory that serializes the conversions of one container (CONVERTER_UID) */
    public const string LOCK_FILE_NAME = 'clouddrive-converter.lock';

    /** The converter's output kept for the server log */
    public const int MAX_OUTPUT_CHARACTERS = 2000;

    /** How long the leftover sweep waits for killed processes to be gone */
    public const int LEFTOVER_SWEEP_WAIT_MILLISECONDS = 1000;

    /** The file of the job's working directory that receives a sandboxed converter's standard output */
    public const string SANDBOX_STANDARD_OUTPUT_FILE_NAME = '.sandbox-standard-output';

    /** How long the sandbox's runtime probe may take */
    public const int SANDBOX_PROBE_TIMEOUT_SECONDS = 20;

    /**
     * The probe job under a seccomp program: SysV shared memory (`ipcmk`, util-linux), memfd_create (`perl`'s
     * syscall, the numbers of x86_64 and aarch64) and a new user namespace (`unshare --user`, util-linux) must answer
     * "Operation not permitted". Anything else (allowed, a missing tool, another error, an architecture without a
     * number here) fails the probe: no sandbox.
     */
    public const string SANDBOX_PROBE_SECCOMP_SCRIPT = <<<'SCRIPT'
        shared_memory=$(ipcmk -M 4096 2>&1)
        case "$shared_memory" in
            *"Operation not permitted"*) ;;
            *) echo "clouddrive-sandbox: the seccomp program does not refuse SysV shared memory: $shared_memory" >&2; exit 1 ;;
        esac
        memfd=$(perl -MPOSIX -e 'my $name = "probe"; my $number = {x86_64 => 319, aarch64 => 279}->{(POSIX::uname())[4]}; if (!defined $number) { print "no memfd_create number for this architecture"; exit; } my $descriptor = syscall($number, $name, 0); print $descriptor < 0 ? "refused: $!" : "allowed";' 2>&1)
        if [ "$memfd" != "refused: Operation not permitted" ]; then
            echo "clouddrive-sandbox: the seccomp program does not refuse memfd_create: $memfd" >&2
            exit 1
        fi
        user_namespace=$(unshare --user true 2>&1)
        case "$user_namespace" in
            *"Operation not permitted"*) ;;
            *) echo "clouddrive-sandbox: the seccomp program does not refuse new user namespaces: $user_namespace" >&2; exit 1 ;;
        esac
        SCRIPT;

    /** Waits between two reads of a sandboxed converter's output */
    public const int SANDBOX_OUTPUT_POLL_MICROSECONDS = 10000;

    /** The exit code of the sandbox's own script when the job's setup inside the sandbox failed */
    public const int SANDBOX_EXIT_SETUP_FAILED = 125;

    /** The prefix of the sandbox script's own error lines */
    public const string SANDBOX_ERROR_PREFIX = 'clouddrive-sandbox:';

    /**
     * Error prefixes of the tools that build the sandbox (bubblewrap, prlimit, the script): a run that ends with one of
     * them never ran the converter, so the conversion is UNAVAILABLE, not refused
     */
    public const array SANDBOX_SETUP_ERROR_PREFIXES = ['bwrap:', 'prlimit:', self::SANDBOX_ERROR_PREFIX];

    /**
     * System paths bound read-only into every converter sandbox beside Core's own: LibreOffice's configuration of the
     * image (Debian keeps `sofficerc` and its registry there); a path missing in the image is left out
     */
    public const array SANDBOX_EXTRA_READ_ONLY_PATHS = ['/etc/libreoffice'];

    /**
     * The sandbox's script (`sh -c`, every value a positional argument, never a string built from one): `$1` the
     * profile directory to copy to /tmp/profile (empty: none), `$2` the output file inside the sandbox (empty: the
     * converter's own standard output is the result), then the converter and its arguments. HOME is the tmpfs. With an
     * output file the converter's standard output goes to standard error, and only the file's content to standard
     * output, after a successful run.
     */
    public const string SANDBOX_SCRIPT = <<<'SCRIPT'
        set -u
        profile_source=$1
        output_file=$2
        shift 2
        HOME=/tmp
        export HOME
        if [ -n "$profile_source" ]; then
            cp -R -- "$profile_source" /tmp/profile || { echo "clouddrive-sandbox: the profile cannot be copied" >&2; exit 125; }
        fi
        mkdir -p /tmp/out || { echo "clouddrive-sandbox: the output directory cannot be created" >&2; exit 125; }
        if [ -z "$output_file" ]; then
            exec "$@"
        fi
        "$@" >&2
        converter_status=$?
        if [ "$converter_status" -ne 0 ]; then
            exit "$converter_status"
        fi
        exec cat -- "$output_file"
        SCRIPT;

    /** The name the sandbox script runs under (`$0`) */
    public const string SANDBOX_SCRIPT_NAME = 'clouddrive-sandbox';

    /**
     * Mount points bubblewrap creates writable that Core's sandbox must remount read-only after its last mount
     * (`--remount-ro`): the sandbox's root tmpfs and its `/dev` tmpfs (with `/dev/shm`) have no size cap of their own,
     * so a job could fill the pod's memory beside its scratch. The only writable mount left is the job's `/tmp` of its
     * reserved size.
     */
    public const array SANDBOX_READ_ONLY_REMOUNTS = ['/', '/dev'];

    /** The only tmpfs a converter sandbox may have: `/tmp`, of the job's reserved size */
    public const string SANDBOX_TMPFS_PATH = '/tmp';

    /** bubblewrap options that bind a host path writable (`<option> <source> <destination>`) */
    public const array BUBBLEWRAP_WRITABLE_BIND_OPTIONS = ['--bind', '--dev-bind', '--bind-try', '--dev-bind-try', '--bind-fd', '--overlay', '--tmp-overlay'];

    /** The network namespace modes of Core's sandbox: the mount check covers the arguments of each */
    public const array SANDBOX_NETWORK_NAMESPACE_MODES = [IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE, IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP];

    /** bubblewrap options that bind a host path read-only (`<option> <source> <destination>`) */
    public const array BUBBLEWRAP_READ_ONLY_BIND_OPTIONS = ['--ro-bind', '--ro-bind-try', '--ro-bind-fd'];

    /** bubblewrap options that mount something (the remounts must come after the last of them) */
    public const array BUBBLEWRAP_MOUNT_OPTIONS = ['--bind', '--ro-bind', '--dev-bind', '--bind-try', '--ro-bind-try', '--dev-bind-try', '--tmpfs', '--dev', '--proc', '--mqueue', '--symlink', '--dir', '--file', '--bind-data', '--ro-bind-data', '--bind-fd', '--ro-bind-fd', '--overlay', '--tmp-overlay', '--ro-overlay'];

    /** @var bool Whether {@see $sandboxRuntimeProblem} holds the probe of this process */
    protected static bool $isSandboxRuntimeProbed = false;

    /** @var string|null Why the sandbox cannot run in this container (the probe, once per process); null = it runs */
    protected static ?string $sandboxRuntimeProblem = null;

    /** @var array<string, DriveConverterIdentity|false> The runner's `probe` by runner path, once per process */
    protected static array $converterIdentitiesByRunnerBinary = [];

    /** @var bool The weaker isolation was written to the issues log by this process (once per process) */
    protected static bool $isWeakIsolationLogged = false;

    /**
     * The runner when it is configured and executable; null otherwise.
     */
    public function findRunnerBinary(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): ?string
    {
        $converterRunnerBinary = $driveOfficeRenditionSettings->converterRunnerBinary;
        if ($converterRunnerBinary === null || !str_starts_with($converterRunnerBinary, '/') || !is_file($converterRunnerBinary) || !is_executable($converterRunnerBinary)) {
            return null;
        }
        return $converterRunnerBinary;
    }

    /**
     * The converter identity when the runner can switch to it in this container (its `probe`, once per process);
     * null without a runner or without the capabilities.
     */
    public function findConverterIdentity(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): ?DriveConverterIdentity
    {
        $converterRunnerBinary = $this->findRunnerBinary($driveOfficeRenditionSettings);
        if ($converterRunnerBinary === null) {
            return null;
        }
        if (!array_key_exists($converterRunnerBinary, static::$converterIdentitiesByRunnerBinary)) {
            static::$converterIdentitiesByRunnerBinary[$converterRunnerBinary] = $this->probeConverterIdentity($converterRunnerBinary) ?? false;
        }
        $driveConverterIdentity = static::$converterIdentitiesByRunnerBinary[$converterRunnerBinary];
        return $driveConverterIdentity instanceof DriveConverterIdentity ? $driveConverterIdentity : null;
    }

    /** Forgets the probes of this process (tests, a runner installed while the worker runs) */
    public static function resetProbedConverterIdentities(): void
    {
        static::$converterIdentitiesByRunnerBinary = [];
        static::$isWeakIsolationLogged = false;
        static::$isSandboxRuntimeProbed = false;
        static::$sandboxRuntimeProblem = null;
    }

    /**
     * Takes an answer of the sandbox probe for this process instead of probing (tests; a start check that probed
     * already). null = the sandbox runs here.
     */
    public static function rememberSandboxRuntimeProblem(?string $sandboxRuntimeProblem): void
    {
        static::$isSandboxRuntimeProbed = true;
        static::$sandboxRuntimeProblem = $sandboxRuntimeProblem;
    }

    /**
     * Why a conversion with isolation `sandbox` cannot run here, as a sentence for the status and the log; null when it
     * can: a `commandPrefix` (it would run outside the sandbox's rules), an unreadable seccomp program, or a container
     * that cannot run the sandbox ({@see findSandboxRuntimeProblem()}).
     */
    public function findSandboxProblem(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): ?string
    {
        if ($driveOfficeRenditionSettings->commandPrefix !== []) {
            return 'officeRenditions.commandPrefix is set, which the converter sandbox does not run (isolation sandbox, forced in multi-tenant mode): remove it';
        }
        $sandboxSeccompProgramPath = $driveOfficeRenditionSettings->sandboxSeccompProgramPath;
        if ($sandboxSeccompProgramPath !== null && (!str_starts_with($sandboxSeccompProgramPath, '/') || !is_file($sandboxSeccompProgramPath) || !is_readable($sandboxSeccompProgramPath))) {
            return 'officeRenditions.sandboxSeccompProgramPath names no readable file (an absolute path to a compiled seccomp BPF program)';
        }
        if ($sandboxSeccompProgramPath === null && DriveTenantRegistryLoader::isMultiTenantMode()) {
            return 'officeRenditions.sandboxSeccompProgramPath is empty: multi-tenant mode runs a converter only under the seccomp program that refuses SysV IPC and memfd_create (the image\'s ' . DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH . ')';
        }
        $driveConverterSandboxRequest = DriveConverterSandboxRequest::create($this->findSandboxScratchBytes($driveOfficeRenditionSettings), 1);
        // the arguments of every network namespace mode Core may choose (it adapts them per mode)
        $probeSettings = $this->buildSandboxSettings($driveOfficeRenditionSettings, '/nonexistent/clouddrive-sandbox-job', $driveConverterSandboxRequest);
        foreach (static::SANDBOX_NETWORK_NAMESPACE_MODES as $networkNamespaceMode) {
            $writableMountProblem = static::findWritableMountProblem(
                IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode('/nonexistent/clouddrive-sandbox-job', $probeSettings, false, $networkNamespaceMode),
                $driveConverterSandboxRequest->scratchBytes
            );
            if ($writableMountProblem !== null) {
                return $writableMountProblem;
            }
        }
        return $this->findSandboxRuntimeProblem();
    }

    /**
     * The bubblewrap arguments a job's sandbox runs with in a network namespace mode: Core's own adaptation
     * ({@see IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode()}), the arguments of the command it
     * builds.
     *
     * @return string[]
     */
    public static function buildSandboxBubblewrapArguments(string $workingDirectory, IsolatedSandboxSettings $isolatedSandboxSettings, string $networkNamespaceMode): array
    {
        return IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode($workingDirectory, $isolatedSandboxSettings, $isolatedSandboxSettings->seccompProgramPath !== null, $networkNamespaceMode);
    }

    /**
     * Why a sandbox with these bubblewrap arguments would leave a job a writable mount beside its `/tmp` of
     * `$scratchBytes` (null = none). Checked:
     * - every mount point of {@see SANDBOX_READ_ONLY_REMOUNTS} remounted read-only after the last mount (Core releases
     *   before the remount, mgamadeus/ddd below 4.3.1, answer with a problem: the sandbox stays off);
     * - no tmpfs but {@see SANDBOX_TMPFS_PATH} of exactly the job's size;
     * - every writable bind ({@see BUBBLEWRAP_WRITABLE_BIND_OPTIONS}: Core binds the working directory read-write) bound
     *   again read-only at the same place later ({@see BUBBLEWRAP_READ_ONLY_BIND_OPTIONS}), unless its destination is
     *   one of `$allowedWritableBindPaths` (the drive allows none).
     * Not checked: what a mount's source holds, and the system directories Core binds read-only.
     *
     * @param string[] $bubblewrapArguments {@see IsolatedProcess::buildBubblewrapArguments()}
     * @param string[] $allowedWritableBindPaths destinations a job may write on the host
     */
    public static function findWritableMountProblem(array $bubblewrapArguments, int $scratchBytes, array $allowedWritableBindPaths = []): ?string
    {
        $bubblewrapArguments = array_values($bubblewrapArguments);
        $lastMountIndex = -1;
        $remountIndexesByPath = [];
        $writableBindIndexesByPath = [];
        $readOnlyBindIndexesByPath = [];
        foreach ($bubblewrapArguments as $argumentIndex => $argument) {
            if (in_array($argument, static::BUBBLEWRAP_MOUNT_OPTIONS, true)) {
                $lastMountIndex = $argumentIndex;
            }
            if ($argument === '--remount-ro' && isset($bubblewrapArguments[$argumentIndex + 1])) {
                $remountIndexesByPath[$bubblewrapArguments[$argumentIndex + 1]] = $argumentIndex;
            }
            if (in_array($argument, static::BUBBLEWRAP_WRITABLE_BIND_OPTIONS, true)) {
                // the destination: `--overlay <rwsrc> <workdir> <dest>`, `--tmp-overlay <dest>`, else `<src> <dest>`
                $destinationOffset = match ($argument) {
                    '--overlay' => 3,
                    '--tmp-overlay' => 1,
                    default => 2,
                };
                $writableBindIndexesByPath[rtrim((string)($bubblewrapArguments[$argumentIndex + $destinationOffset] ?? ''), '/')] = $argumentIndex;
            }
            if (in_array($argument, static::BUBBLEWRAP_READ_ONLY_BIND_OPTIONS, true)) {
                $readOnlyBindIndexesByPath[rtrim((string)($bubblewrapArguments[$argumentIndex + 2] ?? ''), '/')] = $argumentIndex;
            }
            if ($argument === '--tmpfs') {
                $tmpfsPath = $bubblewrapArguments[$argumentIndex + 1] ?? '';
                $tmpfsSize = ($bubblewrapArguments[$argumentIndex - 2] ?? '') === '--size' ? (int)($bubblewrapArguments[$argumentIndex - 1] ?? 0) : 0;
                if ($tmpfsPath !== static::SANDBOX_TMPFS_PATH || $tmpfsSize !== $scratchBytes) {
                    return sprintf('the converter sandbox would get a tmpfs on %s that is not the job\'s /tmp of %d bytes', $tmpfsPath, $scratchBytes);
                }
            }
        }
        $allowedWritableBindPaths = array_map(static fn(string $path): string => rtrim($path, '/'), $allowedWritableBindPaths);
        foreach ($writableBindIndexesByPath as $writableBindPath => $writableBindIndex) {
            if (!in_array($writableBindPath, $allowedWritableBindPaths, true) && ($readOnlyBindIndexesByPath[$writableBindPath] ?? -1) < $writableBindIndex) {
                return sprintf('the converter sandbox would bind %s writable: a job writes nothing on the host', $writableBindPath === '' ? '/' : $writableBindPath);
            }
        }
        foreach (static::SANDBOX_READ_ONLY_REMOUNTS as $readOnlyPath) {
            if (($remountIndexesByPath[$readOnlyPath] ?? -1) < $lastMountIndex) {
                return sprintf(
                    'the converter sandbox would leave %s writable without a size cap (Core\'s IsolatedProcess::createSandboxed() remounts it read-only from mgamadeus/ddd 4.3.1 on): renditions and merges stay off',
                    $readOnlyPath
                );
            }
        }
        return null;
    }

    /**
     * Why this container cannot run the converter sandbox (once per process); null when it can. The probe runs the
     * sandbox as a job does (bubblewrap, `prlimit` and the script inside it), so a container without bubblewrap,
     * without user namespaces (Docker's default seccomp and AppArmor profiles) or with a masked `/proc` (Docker's
     * default; `systempaths=unconfined`, Kubernetes `procMount: Unmasked` or gVisor) answers with a problem.
     */
    public function findSandboxRuntimeProblem(): ?string
    {
        if (!static::$isSandboxRuntimeProbed) {
            static::$sandboxRuntimeProblem = $this->probeSandboxRuntime();
            static::$isSandboxRuntimeProbed = true;
        }
        return static::$sandboxRuntimeProblem;
    }

    protected function probeSandboxRuntime(): ?string
    {
        $unavailableText = 'the converter sandbox cannot run in this container (docs/operations.md › Converter isolation): ';
        if (PHP_OS_FAMILY !== 'Linux') {
            return $unavailableText . 'it needs Linux';
        }
        if ((new ExecutableFinder())->find('bwrap') === null) {
            return $unavailableText . 'bubblewrap (bwrap) is not installed';
        }
        if ((new ExecutableFinder())->find('prlimit') === null) {
            return $unavailableText . 'prlimit (util-linux) is not installed';
        }
        if (!IsolatedProcess::isSandboxAvailable()) {
            return $unavailableText . 'bubblewrap cannot create its namespaces (user namespaces refused, or /proc masked)';
        }
        $probeWorkingDirectory = null;
        try {
            $probeWorkingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-probe');
            // the configured seccomp program: with one, the probe job must find SysV shared memory refused (a program
            // that allows it is no program for this sandbox)
            $probeSettings = DriveOfficeRenditionSettings::fromConfig();
            $driveConverterRun = $this->runConverterInSandbox(
                $probeSettings,
                $probeWorkingDirectory,
                'sh',
                ['-c', $probeSettings->sandboxSeccompProgramPath !== null ? static::SANDBOX_PROBE_SECCOMP_SCRIPT : 'true'],
                static::SANDBOX_PROBE_TIMEOUT_SECONDS,
                false,
                DriveConverterSandboxRequest::create(1024 * 1024, 1024)
            );
            return $driveConverterRun->exitCode === 0 ? null : $unavailableText . 'the probe job failed: ' . $driveConverterRun->output;
        } catch (\Throwable $throwable) {
            return $unavailableText . 'the probe job failed: ' . mb_substr($throwable->getMessage(), 0, static::MAX_OUTPUT_CHARACTERS);
        } finally {
            if ($probeWorkingDirectory !== null) {
                IsolatedProcess::removeWorkingDirectory($probeWorkingDirectory);
            }
        }
    }

    /**
     * A fresh private working directory (0700) for one converter job: below the active tenant's temp directory in
     * multi-tenant mode (`<temp>/drive/<tenant>/<pid>/`, emptied when the process leaves the tenant), else below the
     * system's temp directory. Removed with {@see IsolatedProcess::removeWorkingDirectory()}.
     *
     * @throws InternalErrorException
     */
    public function createJobWorkingDirectory(string $purpose): string
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            return IsolatedProcess::createWorkingDirectory($purpose);
        }
        $workingDirectory = rtrim($driveTenantContextService->getTemporaryDirectory(), '/') . '/ddd-'
            . preg_replace('/[^a-z0-9-]/', '', strtolower($purpose)) . '-' . bin2hex(random_bytes(8));
        if (!mkdir($workingDirectory, 0700) && !is_dir($workingDirectory)) {
            throw new InternalErrorException('The working directory of the converter job cannot be created.');
        }
        return $workingDirectory;
    }

    /**
     * The sandbox's tmpfs size for a job of the active tenant: its `limits.renditionScratchBytes` in multi-tenant mode
     * when the tenant file sets it, else `sandboxScratchBytes`.
     */
    public function findSandboxScratchBytes(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): int
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $tenantScratchBytes = $driveTenantContextService->isMultiTenantMode()
            ? $driveTenantContextService->getActiveTenant()?->limits->renditionScratchBytes
            : null;
        return $tenantScratchBytes !== null && $tenantScratchBytes > 0 ? $tenantScratchBytes : $driveOfficeRenditionSettings->sandboxScratchBytes;
    }

    protected function probeConverterIdentity(string $converterRunnerBinary): ?DriveConverterIdentity
    {
        $probeWorkingDirectory = IsolatedProcess::createWorkingDirectory('converter-probe');
        try {
            $probeProcess = IsolatedProcess::create($converterRunnerBinary, ['probe'], $probeWorkingDirectory, static::RUNNER_HELPER_TIMEOUT_SECONDS, null);
            $probeProcess->run();
            return $probeProcess->getExitCode() === 0 ? DriveConverterIdentity::fromProbeOutput($probeProcess->getOutput()) : null;
        } catch (ProcessTimedOutException | InternalErrorException) {
            return null;
        } finally {
            IsolatedProcess::removeWorkingDirectory($probeWorkingDirectory);
        }
    }

    /**
     * The isolation a conversion gets now ({@see DriveConverterRun::ISOLATION_LEVELS}).
     *
     * @throws DriveOfficeRenditionFailedException `converterUid` without the converter identity, an unknown `isolation`
     */
    public function findIsolationLevel(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): string
    {
        $isolation = $driveOfficeRenditionSettings->isolation;
        if (!in_array($isolation, DriveOfficeRenditionSettings::ISOLATIONS, true)) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                sprintf('officeRenditions.isolation "%s" is none of %s', $isolation, implode(', ', DriveOfficeRenditionSettings::ISOLATIONS))
            );
        }
        if ($isolation === DriveOfficeRenditionSettings::ISOLATION_SANDBOX) {
            $sandboxProblem = $this->findSandboxProblem($driveOfficeRenditionSettings);
            if ($sandboxProblem !== null) {
                throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $sandboxProblem);
            }
            return DriveConverterRun::ISOLATION_LEVEL_SANDBOX;
        }
        $hasRunner = $this->findRunnerBinary($driveOfficeRenditionSettings) !== null;
        // a commandPrefix is the host's own wrapper (it may switch the uid itself): the runner never switches around it
        $isConverterUidPossible = $isolation !== DriveOfficeRenditionSettings::ISOLATION_SAME_UID
            && $driveOfficeRenditionSettings->commandPrefix === []
            && $this->findConverterIdentity($driveOfficeRenditionSettings) !== null;
        if ($isConverterUidPossible) {
            return DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID;
        }
        if ($isolation === DriveOfficeRenditionSettings::ISOLATION_CONVERTER_UID) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                $driveOfficeRenditionSettings->commandPrefix !== []
                    ? 'officeRenditions.isolation is converterUid, which a commandPrefix rules out'
                    : 'officeRenditions.isolation is converterUid, but the converter runner cannot switch to the converter uid here (no runner, or the container drops SETUID / SETGID or sets no_new_privs; docs/operations.md › Converter isolation)'
            );
        }
        return $hasRunner ? DriveConverterRun::ISOLATION_LEVEL_SAME_UID_RUNNER : DriveConverterRun::ISOLATION_LEVEL_SAME_UID;
    }

    /**
     * Runs the converter in the job's working directory under the strongest isolation available and kills whatever it
     * left behind, also when it timed out.
     *
     * @param string $workingDirectory server-generated (IsolatedProcess::createWorkingDirectory())
     * @param string $binary the converter: a plain name on the safe PATH or an absolute path
     * @param string[] $arguments server-generated words
     * @param DriveConverterSandboxRequest|null $driveConverterSandboxRequest the job's sandbox (isolation SANDBOX);
     *     null = the converter's standard output is the result, the tmpfs of {@see findSandboxScratchBytes()}
     * @throws DriveOfficeRenditionFailedException no isolation as configured, the runner failed, survivors
     * @throws InternalErrorException a binary that is not installed
     * @throws ProcessTimedOutException the backstop timeout of the process (the leftovers are killed first)
     */
    public function runConverter(
        DriveOfficeRenditionSettings $driveOfficeRenditionSettings,
        string $workingDirectory,
        string $binary,
        array $arguments,
        ?int $timeoutSeconds = null,
        bool $isAddressSpaceCapped = true,
        bool $appliesCommandPrefix = true,
        ?DriveConverterSandboxRequest $driveConverterSandboxRequest = null
    ): DriveConverterRun {
        if (!$appliesCommandPrefix) {
            $driveOfficeRenditionSettings = clone $driveOfficeRenditionSettings;
            $driveOfficeRenditionSettings->commandPrefix = [];
        }
        $isolationLevel = $this->findIsolationLevel($driveOfficeRenditionSettings);
        if ($isolationLevel === DriveConverterRun::ISOLATION_LEVEL_SANDBOX) {
            return $this->runConverterInSandbox(
                $driveOfficeRenditionSettings,
                $workingDirectory,
                $binary,
                $arguments,
                $timeoutSeconds,
                $isAddressSpaceCapped,
                $driveConverterSandboxRequest ?? DriveConverterSandboxRequest::create(
                    $this->findSandboxScratchBytes($driveOfficeRenditionSettings),
                    DriveOfficeRenditionsService::MAX_RENDITION_BYTES
                )
            );
        }
        if ($isolationLevel !== DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID && $driveOfficeRenditionSettings->isolation === DriveOfficeRenditionSettings::ISOLATION_AUTO) {
            $this->logWeakIsolationOnce($isolationLevel);
        }
        $converterCommand = $this->buildConverterCommand($driveOfficeRenditionSettings, $isolationLevel, $binary, $arguments);
        $lockHandle = null;
        $killedLeftoverProcessCount = 0;
        try {
            if ($isolationLevel === DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID) {
                // the lock first: no converter of another job runs while this job's directory is open to the group
                $lockHandle = $this->acquireConverterLock();
                $converterGid = (int)$this->findConverterIdentity($driveOfficeRenditionSettings)?->gid;
                // a worker that died mid-conversion left its converter and its job directory behind: end and close both
                $this->sweepConverterProcesses($driveOfficeRenditionSettings, $workingDirectory);
                $this->closeStaleConverterJobDirectories($driveOfficeRenditionSettings, sys_get_temp_dir(), $workingDirectory, $converterGid);
                $this->grantConverterGroupAccess($workingDirectory, $converterGid);
                $this->grantConverterGroupTraversalOfAncestors($workingDirectory, $converterGid);
            }
            $converterProcess = IsolatedProcess::create(
                $converterCommand[0],
                array_slice($converterCommand, 1),
                $workingDirectory,
                $timeoutSeconds ?? $driveOfficeRenditionSettings->timeoutSeconds,
                $isAddressSpaceCapped ? $driveOfficeRenditionSettings->addressSpaceBytes : null
            );
            try {
                $converterProcess->run();
            } finally {
                if ($isolationLevel === DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID) {
                    $this->sweepConverterProcesses($driveOfficeRenditionSettings, $workingDirectory);
                }
                $killedLeftoverProcessCount = $this->killLeftoverProcessesOfWorkingDirectory($workingDirectory);
            }
        } finally {
            if ($lockHandle !== null) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
        $exitCode = $converterProcess->getExitCode();
        if (in_array($exitCode, [static::RUNNER_EXIT_FAILED, static::RUNNER_EXIT_NO_IDENTITY], true) && $isolationLevel !== DriveConverterRun::ISOLATION_LEVEL_SAME_UID
            && str_contains($converterProcess->getErrorOutput(), 'clouddrive-converter-run:')) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                'the converter runner failed: ' . mb_substr(trim($converterProcess->getErrorOutput()), 0, static::MAX_OUTPUT_CHARACTERS)
            );
        }
        $driveConverterRun = DriveConverterRun::create(
            $exitCode,
            mb_substr(trim($converterProcess->getOutput() . ' ' . $converterProcess->getErrorOutput()), 0, static::MAX_OUTPUT_CHARACTERS),
            $isolationLevel,
            $killedLeftoverProcessCount
        );
        $driveConverterRun->standardOutput = $converterProcess->getOutput();
        return $driveConverterRun;
    }

    /**
     * Runs one converter job in a bubblewrap sandbox of its own (class docblock, SANDBOX): the working directory is
     * bound read-only, so nothing of the host is written; the result is the job's standard output, streamed into
     * {@see SANDBOX_STANDARD_OUTPUT_FILE_NAME} of the working directory (by this process, outside the sandbox) and
     * stopped above {@see DriveConverterSandboxRequest::$maxOutputBytes}. The sandbox's processes are killed by their
     * PID namespace afterwards, also after a timeout or a refused output.
     *
     * @param string[] $arguments server-generated words
     * @throws DriveOfficeRenditionFailedException the sandbox could not be built (UNAVAILABLE), the output exceeded
     *     its cap (TOO_LARGE)
     * @throws InternalErrorException a binary that is not installed, or bubblewrap missing
     * @throws ProcessTimedOutException the backstop timeout of the process
     */
    public function runConverterInSandbox(
        DriveOfficeRenditionSettings $driveOfficeRenditionSettings,
        string $workingDirectory,
        string $binary,
        array $arguments,
        ?int $timeoutSeconds,
        bool $isAddressSpaceCapped,
        DriveConverterSandboxRequest $driveConverterSandboxRequest
    ): DriveConverterRun {
        $workingDirectory = rtrim($workingDirectory, '/');
        $standardOutputFilePath = $workingDirectory . '/' . static::SANDBOX_STANDARD_OUTPUT_FILE_NAME;
        $sandboxCommand = $this->buildSandboxCommand($driveOfficeRenditionSettings, $binary, $arguments, $driveConverterSandboxRequest);
        $isolatedSandboxSettings = $this->buildSandboxSettings($driveOfficeRenditionSettings, $workingDirectory, $driveConverterSandboxRequest);
        $isolatedSandboxProcess = IsolatedProcess::createSandboxed(
            $sandboxCommand[0],
            array_slice($sandboxCommand, 1),
            $workingDirectory,
            $isolatedSandboxSettings,
            $timeoutSeconds ?? $driveOfficeRenditionSettings->timeoutSeconds,
            $isAddressSpaceCapped ? $driveOfficeRenditionSettings->addressSpaceBytes : null
        );
        // this job's own mounts, in the arguments of the mode Core chose (before the process starts): no writable mount
        // beside its /tmp, or no job
        $writableMountProblem = static::findWritableMountProblem(
            static::buildSandboxBubblewrapArguments($workingDirectory, $isolatedSandboxSettings, $isolatedSandboxProcess->networkNamespaceMode),
            $driveConverterSandboxRequest->scratchBytes
        );
        if ($writableMountProblem !== null) {
            $isolatedSandboxProcess->removeSandboxInfoFile();
            throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $writableMountProblem);
        }
        $standardOutputHandle = @fopen($standardOutputFilePath, 'xb');
        if ($standardOutputHandle === false) {
            $isolatedSandboxProcess->removeSandboxInfoFile();
            throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, 'the output file of the sandbox cannot be created');
        }
        $killedProcessIds = [];
        try {
            $errorOutput = $this->streamSandboxOutput($isolatedSandboxProcess, $standardOutputHandle, $driveConverterSandboxRequest->maxOutputBytes);
        } finally {
            fclose($standardOutputHandle);
            if ($isolatedSandboxProcess->process->isRunning()) {
                $isolatedSandboxProcess->process->stop(0);
            }
            // the PID namespace ends with its init; whatever is still in it (a process that escaped the session) is killed
            $killedProcessIds = $isolatedSandboxProcess->killSurvivingProcesses();
            $isolatedSandboxProcess->removeSandboxInfoFile();
        }
        $exitCode = $isolatedSandboxProcess->process->getExitCode();
        $trimmedErrorOutput = trim($errorOutput);
        if ($exitCode !== 0 && $this->isSandboxSetupFailure($trimmedErrorOutput)) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                'the converter sandbox could not be built: ' . mb_substr($trimmedErrorOutput, 0, static::MAX_OUTPUT_CHARACTERS)
            );
        }
        $driveConverterRun = DriveConverterRun::create(
            $exitCode,
            mb_substr($trimmedErrorOutput, 0, static::MAX_OUTPUT_CHARACTERS),
            DriveConverterRun::ISOLATION_LEVEL_SANDBOX,
            count($killedProcessIds)
        );
        $driveConverterRun->standardOutputFilePath = $standardOutputFilePath;
        if ($driveConverterSandboxRequest->outputFilePath === null) {
            // the converter's own output is the result (a text merge, at most maxOutputBytes)
            $driveConverterRun->standardOutput = (string)file_get_contents($standardOutputFilePath);
        }
        return $driveConverterRun;
    }

    /**
     * Reads the sandbox's standard output into the file while it runs (Symfony's buffers are emptied after every read,
     * so nothing of it piles up in this process) and keeps the first part of its standard error.
     *
     * @param resource $standardOutputHandle
     * @return string the first part of the standard error
     * @throws DriveOfficeRenditionFailedException the output exceeded `$maxOutputBytes` (TOO_LARGE; the process is
     *     stopped) or cannot be written
     * @throws ProcessTimedOutException
     */
    protected function streamSandboxOutput(IsolatedSandboxProcess $isolatedSandboxProcess, $standardOutputHandle, int $maxOutputBytes): string
    {
        $process = $isolatedSandboxProcess->process;
        $process->start();
        $writtenBytes = 0;
        $errorOutput = '';
        while (true) {
            $isRunning = $process->isRunning();
            $outputChunk = $process->getIncrementalOutput();
            $process->clearOutput();
            $errorChunk = $process->getIncrementalErrorOutput();
            $process->clearErrorOutput();
            if ($errorChunk !== '' && strlen($errorOutput) < static::MAX_OUTPUT_CHARACTERS * 4) {
                $errorOutput .= substr($errorChunk, 0, static::MAX_OUTPUT_CHARACTERS * 4 - strlen($errorOutput));
            }
            if ($outputChunk !== '') {
                if ($writtenBytes + strlen($outputChunk) > $maxOutputBytes) {
                    $process->stop(0);
                    throw DriveOfficeRenditionFailedException::forReason(
                        DriveOfficeRenditionsService::FAILURE_TOO_LARGE,
                        sprintf('the converter\'s output exceeded %d bytes', $maxOutputBytes)
                    );
                }
                if (fwrite($standardOutputHandle, $outputChunk) !== strlen($outputChunk)) {
                    $process->stop(0);
                    throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, 'the output of the sandbox cannot be written');
                }
                $writtenBytes += strlen($outputChunk);
            }
            if (!$isRunning) {
                return $errorOutput;
            }
            $process->checkTimeout();
            usleep(static::SANDBOX_OUTPUT_POLL_MICROSECONDS);
        }
    }

    /** Whether a sandboxed run ended in building the sandbox, not in the converter (its standard error starts so) */
    protected function isSandboxSetupFailure(string $trimmedErrorOutput): bool
    {
        foreach (static::SANDBOX_SETUP_ERROR_PREFIXES as $setupErrorPrefix) {
            if (str_starts_with($trimmedErrorOutput, $setupErrorPrefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The command run inside the sandbox: `prlimit` with the job's file size, descriptor and process limits around the
     * sandbox script ({@see SANDBOX_SCRIPT}) and the resolved converter.
     *
     * @param string[] $arguments server-generated words
     * @return string[] the binary first
     * @throws InternalErrorException a binary that is not installed
     */
    public function buildSandboxCommand(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $binary, array $arguments, DriveConverterSandboxRequest $driveConverterSandboxRequest): array
    {
        return [
            IsolatedProcess::resolveBinary('prlimit'),
            ...$driveOfficeRenditionSettings->buildSandboxLimitArguments(),
            '--',
            IsolatedProcess::resolveBinary('sh'),
            '-c',
            static::SANDBOX_SCRIPT,
            static::SANDBOX_SCRIPT_NAME,
            (string)$driveConverterSandboxRequest->profileSourceDirectory,
            (string)$driveConverterSandboxRequest->outputFilePath,
            IsolatedProcess::resolveBinary($binary),
            ...array_map('strval', array_values($arguments)),
        ];
    }

    /**
     * The sandbox of one job: Core's defaults (namespaces, read-only system directories, no environment), the working
     * directory bound again read-only over Core's writable bind (so the converter writes only into its tmpfs), the
     * paths of {@see SANDBOX_EXTRA_READ_ONLY_PATHS}, the tmpfs of the job's scratch bytes, the seccomp program when one
     * is configured.
     */
    public function buildSandboxSettings(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, DriveConverterSandboxRequest $driveConverterSandboxRequest): IsolatedSandboxSettings
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->readOnlyBindPaths = [rtrim($workingDirectory, '/')];
        foreach (static::SANDBOX_EXTRA_READ_ONLY_PATHS as $extraReadOnlyPath) {
            if (file_exists($extraReadOnlyPath)) {
                $isolatedSandboxSettings->readOnlyBindPaths[] = $extraReadOnlyPath;
            }
        }
        $isolatedSandboxSettings->tmpfsSizeBytes = $driveConverterSandboxRequest->scratchBytes;
        $isolatedSandboxSettings->seccompProgramPath = $driveOfficeRenditionSettings->sandboxSeccompProgramPath;
        return $isolatedSandboxSettings;
    }

    /**
     * The command line of the converter for an isolation level: the runner (`run [--same-uid] <limits> --`, the limits
     * of {@see DriveOfficeRenditionSettings::buildRunnerLimitArguments()}) before the host's
     * `commandPrefix` and the resolved binary, or the prefix and the binary alone without a runner.
     *
     * Never for a sandboxed job: the sandbox level, a sandbox setting and multi-tenant mode throw (the sandboxed command
     * is {@see buildSandboxCommand()}, run only by {@see runConverter()}); a caller can never get a converter command
     * that runs outside the sandbox where the sandbox is required.
     *
     * @param string[] $arguments
     * @return string[] the binary first
     * @throws InternalErrorException a binary that is not installed
     * @throws DriveOfficeRenditionFailedException the sandbox level, a sandbox setting or multi-tenant mode
     */
    public function buildConverterCommand(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $isolationLevel, string $binary, array $arguments): array
    {
        if (
            $isolationLevel === DriveConverterRun::ISOLATION_LEVEL_SANDBOX
            || $driveOfficeRenditionSettings->isolation === DriveOfficeRenditionSettings::ISOLATION_SANDBOX
            || DriveTenantRegistryLoader::isMultiTenantMode()
        ) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                'a converter command outside the sandbox is refused here: sandboxed jobs run through runConverter() only'
            );
        }
        $converterWords = $driveOfficeRenditionSettings->commandPrefix !== []
            ? [IsolatedProcess::resolveBinary($driveOfficeRenditionSettings->commandPrefix[0]), ...array_slice($driveOfficeRenditionSettings->commandPrefix, 1), IsolatedProcess::resolveBinary($binary)]
            : [IsolatedProcess::resolveBinary($binary)];
        $converterWords = [...$converterWords, ...array_map('strval', array_values($arguments))];
        return match ($isolationLevel) {
            DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID => [(string)$this->findRunnerBinary($driveOfficeRenditionSettings), 'run', ...$driveOfficeRenditionSettings->buildRunnerLimitArguments(), '--', ...$converterWords],
            DriveConverterRun::ISOLATION_LEVEL_SAME_UID_RUNNER => [(string)$this->findRunnerBinary($driveOfficeRenditionSettings), 'run', '--same-uid', ...$driveOfficeRenditionSettings->buildRunnerLimitArguments(), '--', ...$converterWords],
            default => $converterWords,
        };
    }

    /**
     * Hands the job directory to the converter's group: directories 2770 (new entries keep the group), files 0660.
     * The worker's uid is a member of that group (the image), the converter's uid only of its own.
     *
     * @throws DriveOfficeRenditionFailedException
     */
    public function grantConverterGroupAccess(string $workingDirectory, int $converterGid): void
    {
        if ($converterGid <= 0 || !$this->grantConverterGroupAccessToPath($workingDirectory, $converterGid)) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                sprintf('the job directory cannot be handed to the converter group %d (is the worker a member?)', $converterGid)
            );
        }
    }

    /**
     * Lets the converter's uid reach the job directory: every ancestor this worker owns that the converter could not
     * traverse (a consumer's scratch directory of mode 0700, `app:drive:queue:supervise`) gets the converter group and
     * group search (x) only, never read: the converter can open the paths of its job, never list another job's
     * directory. Stops at the first ancestor this worker does not own.
     *
     * @throws DriveOfficeRenditionFailedException
     */
    public function grantConverterGroupTraversalOfAncestors(string $workingDirectory, int $converterGid): void
    {
        $ownUid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $directory = dirname((string)(realpath($workingDirectory) ?: $workingDirectory));
        while ($directory !== '/' && $directory !== '.' && $directory !== '') {
            clearstatcache(true, $directory);
            if (!is_dir($directory) || is_link($directory) || fileowner($directory) !== $ownUid) {
                return;
            }
            $mode = fileperms($directory) & 07777;
            $isTraversable = ($mode & 0001) !== 0 || (filegroup($directory) === $converterGid && ($mode & 0010) !== 0);
            if (!$isTraversable && (!chgrp($directory, $converterGid) || !chmod($directory, ($mode & ~0060) | 0010))) {
                throw DriveOfficeRenditionFailedException::forReason(
                    DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                    sprintf('the converter group %d cannot be given search access to %s', $converterGid, $directory)
                );
            }
            $directory = dirname($directory);
        }
    }

    protected function grantConverterGroupAccessToPath(string $path, int $converterGid): bool
    {
        if (is_link($path)) {
            return true;
        }
        if (!chgrp($path, $converterGid)) {
            return false;
        }
        if (!is_dir($path)) {
            return chmod($path, 0660);
        }
        if (!chmod($path, 02770)) {
            return false;
        }
        foreach (scandir($path) ?: [] as $entryName) {
            if ($entryName === '.' || $entryName === '..') {
                continue;
            }
            if (!$this->grantConverterGroupAccessToPath($path . '/' . $entryName, $converterGid)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The lock of the container's conversions (CONVERTER_UID): the sweep after a run ends every process of the
     * converter uid, so two conversions of one container never overlap.
     *
     * @return resource
     * @throws DriveOfficeRenditionFailedException
     */
    protected function acquireConverterLock()
    {
        return $this->acquireConverterLockInDirectory(sys_get_temp_dir());
    }

    /**
     * The lock file in a directory: opened close-on-exec (no child inherits it, so no converter can unlock it), mode
     * 0600 and owned by this uid (the converter uid can neither open nor hold it). Waits while another conversion runs.
     *
     * @return resource
     * @throws DriveOfficeRenditionFailedException
     */
    public function acquireConverterLockInDirectory(string $lockDirectory)
    {
        $lockFilePath = rtrim($lockDirectory, '/') . '/' . static::LOCK_FILE_NAME;
        $previousUmask = umask(0077);
        try {
            $lockHandle = @fopen($lockFilePath, 'ce');
        } finally {
            umask($previousUmask);
        }
        $lockFileStat = $lockHandle !== false ? fstat($lockHandle) : false;
        $ownUid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($lockHandle === false || $lockFileStat === false || $lockFileStat['uid'] !== $ownUid || !is_file($lockFilePath) || is_link($lockFilePath)
            || (($lockFileStat['mode'] & 0077) !== 0 && !chmod($lockFilePath, 0600)) || !flock($lockHandle, LOCK_EX)) {
            if ($lockHandle !== false) {
                fclose($lockHandle);
            }
            throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, sprintf('the converter lock %s cannot be taken (it must be a file of this uid)', $lockFilePath));
        }
        return $lockHandle;
    }

    /**
     * Closes the job directories a conversion left in the temp directory when its worker died before its cleanup (out
     * of memory, a kill): every directory `ddd-*` of this uid that is open to the converter group, other than the
     * current job's, is swept (runner), removed, and what cannot be removed is closed to the group (0700). Runs under
     * the converter lock, so no other conversion's directory is open meanwhile.
     *
     * @return int the stale directories found
     */
    public function closeStaleConverterJobDirectories(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $temporaryDirectory, string $currentWorkingDirectory, int $converterGid): int
    {
        $temporaryDirectory = rtrim($temporaryDirectory, '/');
        $currentDirectoryName = basename(rtrim($currentWorkingDirectory, '/'));
        $ownUid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $staleDirectoryCount = 0;
        foreach (scandir($temporaryDirectory) ?: [] as $entryName) {
            $entryPath = $temporaryDirectory . '/' . $entryName;
            if (!str_starts_with($entryName, 'ddd-') || $entryName === $currentDirectoryName || is_link($entryPath) || !is_dir($entryPath)
                || fileowner($entryPath) !== $ownUid || filegroup($entryPath) !== $converterGid) {
                continue;
            }
            $staleDirectoryCount++;
            if ($this->findRunnerBinary($driveOfficeRenditionSettings) !== null) {
                try {
                    // opens what the converter closed to itself, so the worker can remove it
                    $this->sweepConverterProcesses($driveOfficeRenditionSettings, $entryPath);
                } catch (DriveOfficeRenditionFailedException) {
                    // closed below in any case
                }
            }
            IsolatedProcess::removeWorkingDirectory($entryPath);
            if (is_dir($entryPath)) {
                chmod($entryPath, 0700);
            }
        }
        return $staleDirectoryCount;
    }

    /**
     * The runner's `sweep` as the converter uid: every process of that uid killed, none left, the directories the
     * converter made opened to the group.
     *
     * @throws DriveOfficeRenditionFailedException processes of the converter uid survived, or the sweep failed
     */
    public function sweepConverterProcesses(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory): void
    {
        $converterRunnerBinary = $this->findRunnerBinary($driveOfficeRenditionSettings);
        if ($converterRunnerBinary === null) {
            throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, 'the converter runner is gone before its sweep');
        }
        try {
            $sweepProcess = IsolatedProcess::create($converterRunnerBinary, ['sweep', $workingDirectory], $workingDirectory, static::RUNNER_HELPER_TIMEOUT_SECONDS, null);
            $sweepProcess->run();
        } catch (ProcessTimedOutException | InternalErrorException $sweepException) {
            throw DriveOfficeRenditionFailedException::forReason(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, 'the converter sweep failed: ' . $sweepException->getMessage());
        }
        if ($sweepProcess->getExitCode() !== 0) {
            throw DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                sprintf('the converter sweep ended with exit code %s: %s', (string)$sweepProcess->getExitCode(), mb_substr(trim($sweepProcess->getErrorOutput()), 0, static::MAX_OUTPUT_CHARACTERS))
            );
        }
    }

    /**
     * Kills every process of the worker's uid (never this one) whose working directory lies in the job directory or
     * whose environment names it as HOME or TMPDIR: a converter process that left its session or its parent. Linux
     * only (`/proc`); elsewhere 0.
     *
     * @return int the processes killed
     */
    public function killLeftoverProcessesOfWorkingDirectory(string $workingDirectory): int
    {
        if (!is_dir('/proc/self') || !function_exists('posix_kill') || !function_exists('posix_getuid')) {
            return 0;
        }
        $workingDirectory = rtrim($workingDirectory, '/');
        $resolvedWorkingDirectory = realpath($workingDirectory) ?: $workingDirectory;
        $killedProcessIds = [];
        foreach ($this->findProcessIdsOfOwnUid() as $processId) {
            if ($this->isProcessOfWorkingDirectory($processId, [$workingDirectory, $resolvedWorkingDirectory])) {
                posix_kill($processId, SIGKILL);
                $killedProcessIds[] = $processId;
            }
        }
        $killedProcessCount = count($killedProcessIds);
        $waitUntil = microtime(true) + static::LEFTOVER_SWEEP_WAIT_MILLISECONDS / 1000;
        while ($killedProcessIds !== [] && microtime(true) < $waitUntil) {
            $killedProcessIds = array_values(array_filter($killedProcessIds, fn(int $processId): bool => $this->isProcessRunning($processId)));
            if ($killedProcessIds !== []) {
                usleep(20000);
            }
        }
        return $killedProcessCount;
    }

    /** @return int[] the processes of this uid in /proc, without this process */
    protected function findProcessIdsOfOwnUid(): array
    {
        $ownUid = posix_getuid();
        $ownProcessId = getmypid();
        $processIds = [];
        foreach (scandir('/proc') ?: [] as $procEntryName) {
            if (!ctype_digit($procEntryName) || (int)$procEntryName === $ownProcessId) {
                continue;
            }
            $processStatus = @file_get_contents('/proc/' . $procEntryName . '/status');
            if (is_string($processStatus) && preg_match('/^Uid:\s+(\d+)/m', $processStatus, $uidMatches) === 1 && (int)$uidMatches[1] === $ownUid) {
                $processIds[] = (int)$procEntryName;
            }
        }
        return $processIds;
    }

    /**
     * @param string[] $workingDirectories the job directory as given and resolved
     */
    protected function isProcessOfWorkingDirectory(int $processId, array $workingDirectories): bool
    {
        $processWorkingDirectory = @readlink('/proc/' . $processId . '/cwd');
        $processEnvironment = @file_get_contents('/proc/' . $processId . '/environ');
        foreach (array_unique($workingDirectories) as $workingDirectory) {
            if (is_string($processWorkingDirectory) && ($processWorkingDirectory === $workingDirectory || str_starts_with($processWorkingDirectory, $workingDirectory . '/'))) {
                return true;
            }
            if (is_string($processEnvironment) && (str_contains("\0" . $processEnvironment, "\0HOME=" . $workingDirectory . "\0")
                || str_contains("\0" . $processEnvironment, "\0TMPDIR=" . $workingDirectory . "\0"))) {
                return true;
            }
        }
        return false;
    }

    /** Whether a process exists and is no zombie */
    public function isProcessRunning(int $processId): bool
    {
        $processStat = @file_get_contents('/proc/' . $processId . '/stat');
        if (!is_string($processStat)) {
            return false;
        }
        $commandEnd = strrpos($processStat, ')');
        $processState = $commandEnd !== false ? substr(ltrim(substr($processStat, $commandEnd + 1)), 0, 1) : '';
        return !in_array($processState, ['Z', 'X', ''], true);
    }

    /** One warning per process while conversions run below the converter uid */
    protected function logWeakIsolationOnce(string $isolationLevel): void
    {
        if (static::$isWeakIsolationLogged) {
            return;
        }
        static::$isWeakIsolationLogged = true;
        $this->logWeakIsolation($isolationLevel);
    }

    protected function logWeakIsolation(string $isolationLevel): void
    {
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        $issuesLogService->logThrowable(
            DriveOfficeRenditionFailedException::forReason(
                DriveOfficeRenditionsService::FAILURE_UNAVAILABLE,
                sprintf('The Office converter runs with the worker\'s uid (%s): a converter exploit can read the worker\'s environment. Install the image\'s converter runner and allow SETUID / SETGID (docs/operations.md › Converter isolation).', $isolationLevel)
            ),
            LogLevel::WARNING,
            ['isolationLevel' => $isolationLevel]
        );
    }
}

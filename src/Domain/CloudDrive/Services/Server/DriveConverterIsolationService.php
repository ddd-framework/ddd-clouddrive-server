<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterIdentity;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterRun;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Psr\Log\LogLevel;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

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
 * `isolation` `auto` takes the strongest level available and logs a warning once per process below CONVERTER_UID;
 * `converterUid` refuses to convert without it; `sameUid` never switches.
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
     * @throws DriveOfficeRenditionFailedException no isolation as configured, the runner failed, survivors
     * @throws InternalErrorException a binary that is not installed
     * @throws ProcessTimedOutException the backstop timeout of the process (the leftovers are killed first)
     */
    public function runConverter(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, string $binary, array $arguments, ?int $timeoutSeconds = null, bool $isAddressSpaceCapped = true, bool $appliesCommandPrefix = true): DriveConverterRun
    {
        if (!$appliesCommandPrefix) {
            $driveOfficeRenditionSettings = clone $driveOfficeRenditionSettings;
            $driveOfficeRenditionSettings->commandPrefix = [];
        }
        $isolationLevel = $this->findIsolationLevel($driveOfficeRenditionSettings);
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
     * The command line of the converter for an isolation level: the runner (`run [--same-uid] <limits> --`, the limits
     * of {@see DriveOfficeRenditionSettings::buildRunnerLimitArguments()}) before the host's
     * `commandPrefix` and the resolved binary, or the prefix and the binary alone without a runner.
     *
     * @param string[] $arguments
     * @return string[] the binary first
     * @throws InternalErrorException a binary that is not installed
     */
    public function buildConverterCommand(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $isolationLevel, string $binary, array $arguments): array
    {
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

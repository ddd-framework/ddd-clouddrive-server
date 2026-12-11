<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterIdentity;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterRun;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use PHPUnit\Framework\TestCase;

/**
 * The Office converter runs away from the worker (docs/operations.md › Converter isolation): as the converter uid
 * where the image's runner can switch, with an environment that holds no variable of the worker, and nothing it
 * started outlives the job, also a child that left with setsid(). A fake converter (a shell script) stands in for
 * LibreOffice. The process tests need Linux (/proc, setsid); the uid test needs the image's runner with its
 * capabilities (e.g. inside the image: docker run … php vendor/bin/phpunit --filter DriveConverterIsolationTest).
 */
class DriveConverterIsolationTest extends TestCase
{
    protected const string SECRET_VARIABLE_NAME = 'CLOUDDRIVE_TEST_CONVERTER_SECRET';

    protected const string SECRET_VALUE = 'not-for-the-converter-0123456789';

    /** @var string[] What the converter's shell may add to the runner's four variables */
    protected const array SHELL_VARIABLE_NAMES = ['PWD', 'OLDPWD', 'SHLVL', '_'];

    protected ?string $scriptDirectory = null;

    protected ?string $workingDirectory = null;

    protected function setUp(): void
    {
        DriveConverterIsolationService::resetProbedConverterIdentities();
    }

    protected function tearDown(): void
    {
        putenv(static::SECRET_VARIABLE_NAME);
        unset($_ENV[static::SECRET_VARIABLE_NAME], $_SERVER[static::SECRET_VARIABLE_NAME]);
        if ($this->workingDirectory !== null) {
            IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        }
        if ($this->scriptDirectory !== null) {
            IsolatedProcess::removeWorkingDirectory($this->scriptDirectory);
        }
        DriveConverterIsolationService::resetProbedConverterIdentities();
    }

    public function testTheSettingsReadTheIsolation(): void
    {
        $defaultSettings = DriveOfficeRenditionSettings::fromArray([]);
        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_AUTO, $defaultSettings->isolation);
        $this->assertSame(DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY, $defaultSettings->converterRunnerBinary);
        $strictSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'converterUid', 'converterRunnerBinary' => null]);
        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_CONVERTER_UID, $strictSettings->isolation);
        $this->assertNull($strictSettings->converterRunnerBinary);
    }

    public function testTheRunnerGetsTheLimitsOfTheSettings(): void
    {
        $defaultSettings = DriveOfficeRenditionSettings::fromArray([]);
        $this->assertSame(512 * 1024 * 1024, $defaultSettings->maxFileBytes);
        $this->assertSame(1024, $defaultSettings->maxOpenFiles);
        $this->assertSame(256, $defaultSettings->maxProcesses);
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray([
            'converterRunnerBinary' => '/bin/sh',
            'maxFileBytes' => 1048576,
            'maxOpenFiles' => 64,
            'maxProcesses' => 32,
        ]);
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $this->assertSame(
            ['/bin/sh', 'run', '--max-file-bytes', '1048576', '--max-open-files', '64', '--max-processes', '32', '--', '/bin/echo', '--headless'],
            $driveConverterIsolationService->buildConverterCommand($driveOfficeRenditionSettings, DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID, '/bin/echo', ['--headless'])
        );
        $this->assertSame(
            ['/bin/sh', 'run', '--same-uid', '--max-file-bytes', '1048576', '--max-open-files', '64', '--max-processes', '32', '--', '/bin/echo'],
            $driveConverterIsolationService->buildConverterCommand($driveOfficeRenditionSettings, DriveConverterRun::ISOLATION_LEVEL_SAME_UID_RUNNER, '/bin/echo', [])
        );
        $invalidLimitSettings = DriveOfficeRenditionSettings::fromArray(['maxOpenFiles' => 0, 'maxProcesses' => 'x']);
        $this->assertSame(1024, $invalidLimitSettings->maxOpenFiles, 'a non-positive limit keeps the default');
        $this->assertSame(256, $invalidLimitSettings->maxProcesses, 'a non-numeric limit keeps the default');
    }

    public function testTheConverterGroupGetsSearchAccessToTheAncestorsOfTheJobDirectory(): void
    {
        // under /tmp (root's, sticky): the walk stops there, as at the scratch root of a supervised consumer
        $scratchRoot = '/tmp/drive-traversal-test-' . bin2hex(random_bytes(4));
        $consumerDirectory = $scratchRoot . '/host_drive_render';
        $jobDirectory = $consumerDirectory . '/ddd-job';
        mkdir($jobDirectory, 0700, true);
        chmod($scratchRoot, 0700);
        chmod($consumerDirectory, 0700);
        try {
            $converterGid = posix_getgid();
            (new DriveConverterIsolationService())->grantConverterGroupTraversalOfAncestors($jobDirectory, $converterGid);
            foreach ([$scratchRoot, $consumerDirectory] as $ancestorDirectory) {
                clearstatcache();
                $this->assertSame(0710, fileperms($ancestorDirectory) & 07777, 'search for the group, never read: ' . $ancestorDirectory);
                $this->assertSame($converterGid, filegroup($ancestorDirectory));
            }
            $this->assertSame(0700, fileperms($jobDirectory) & 07777, 'the job directory itself is grantConverterGroupAccess()\'s');
        } finally {
            exec('rm -rf ' . escapeshellarg($scratchRoot));
        }
    }

    public function testTheProbeLineNamesTheIdentity(): void
    {
        $driveConverterIdentity = DriveConverterIdentity::fromProbeOutput("uid=10001 gid=10002\n");
        $this->assertNotNull($driveConverterIdentity);
        $this->assertSame(10001, $driveConverterIdentity->uid);
        $this->assertSame(10002, $driveConverterIdentity->gid);
        $this->assertNull(DriveConverterIdentity::fromProbeOutput('uid=0 gid=0'), 'never root');
        $this->assertNull(DriveConverterIdentity::fromProbeOutput('cannot switch'));
    }

    public function testConverterUidRefusesWithoutTheRunner(): void
    {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'converterUid', 'converterRunnerBinary' => null]);
        try {
            $this->getDriveConverterIsolationService()->findIsolationLevel($driveOfficeRenditionSettings);
            $this->fail('converterUid without a runner must refuse');
        } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
            $this->assertSame(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $driveOfficeRenditionFailedException->reasonCode);
        }
    }

    public function testAnUnknownIsolationIsRefused(): void
    {
        $this->expectException(DriveOfficeRenditionFailedException::class);
        $this->getDriveConverterIsolationService()->findIsolationLevel(DriveOfficeRenditionSettings::fromArray(['isolation' => 'converterUID']));
    }

    public function testWithoutARunnerTheConverterStartsDirectly(): void
    {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => 'sameUid', 'converterRunnerBinary' => null]);
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $this->assertSame(DriveConverterRun::ISOLATION_LEVEL_SAME_UID, $driveConverterIsolationService->findIsolationLevel($driveOfficeRenditionSettings));
        $converterCommand = $driveConverterIsolationService->buildConverterCommand($driveOfficeRenditionSettings, DriveConverterRun::ISOLATION_LEVEL_SAME_UID, '/bin/sh', ['-c', 'true']);
        $this->assertSame(['/bin/sh', '-c', 'true'], $converterCommand);
    }

    public function testTheConverterRunsAsTheConverterUid(): void
    {
        $this->requireLinuxProcesses();
        $driveOfficeRenditionSettings = $this->buildSettings(DriveOfficeRenditionSettings::ISOLATION_CONVERTER_UID);
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $driveConverterIdentity = $driveConverterIsolationService->findConverterIdentity($driveOfficeRenditionSettings);
        if ($driveConverterIdentity === null) {
            $this->markTestSkipped('The converter runner cannot switch to the converter uid on this host (no runner at ' . DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY . ', no SETUID / SETGID, or no_new_privs): run the suite inside the image.');
        }
        $driveConverterRun = $this->runFakeConverter($driveOfficeRenditionSettings, false);
        $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
        $this->assertSame(DriveConverterRun::ISOLATION_LEVEL_CONVERTER_UID, $driveConverterRun->isolationLevel);
        $converterUid = (int)trim((string)file_get_contents($this->workingDirectory . '/out/uid'));
        $this->assertSame($driveConverterIdentity->uid, $converterUid);
        $this->assertNotSame(posix_getuid(), $converterUid, 'the converter never runs with the worker\'s uid');
        $this->assertSame('', trim((string)file_get_contents($this->workingDirectory . '/out/worker-environ')), 'the converter cannot read the worker\'s /proc/<pid>/environ');
        $this->assertSame('%PDF-1.4 fake', (string)file_get_contents($this->workingDirectory . '/out/source.pdf'), 'the worker reads the converter\'s output');
        $this->assertEscapedChildIsGone();
        IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        $this->assertDirectoryDoesNotExist($this->workingDirectory, 'the worker removes what the converter made');
    }

    public function testAChildThatLeftItsSessionIsKilledAfterTheJob(): void
    {
        $this->requireLinuxProcesses();
        foreach ([DriveOfficeRenditionSettings::ISOLATION_AUTO, DriveOfficeRenditionSettings::ISOLATION_SAME_UID, 'no runner'] as $isolation) {
            $driveOfficeRenditionSettings = $isolation === 'no runner'
                ? $this->buildSettings(DriveOfficeRenditionSettings::ISOLATION_SAME_UID, false)
                : $this->buildSettings($isolation);
            $driveConverterRun = $this->runFakeConverter($driveOfficeRenditionSettings, false);
            $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
            $this->assertEscapedChildIsGone($isolation . ' (' . $driveConverterRun->isolationLevel . ')');
            IsolatedProcess::removeWorkingDirectory((string)$this->workingDirectory);
        }
    }

    public function testAChildWithoutAnyTraceOfTheJobIsKilledByTheRunner(): void
    {
        $this->requireLinuxProcesses();
        $driveOfficeRenditionSettings = $this->buildSettings(DriveOfficeRenditionSettings::ISOLATION_SAME_UID);
        if ($this->getDriveConverterIsolationService()->findRunnerBinary($driveOfficeRenditionSettings) === null) {
            $this->markTestSkipped('No converter runner at ' . DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY . ': a child that left its session, its working directory and its environment is only caught by the runner (subreaper) or the converter uid. Run the suite inside the image.');
        }
        $driveConverterRun = $this->runFakeConverter($driveOfficeRenditionSettings, true);
        $this->assertSame(DriveConverterRun::ISOLATION_LEVEL_SAME_UID_RUNNER, $driveConverterRun->isolationLevel);
        $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
        $this->assertEscapedChildIsGone();
    }

    public function testTheConverterEnvironmentHoldsNoVariableOfTheWorker(): void
    {
        $this->requireLinuxProcesses();
        foreach ([DriveOfficeRenditionSettings::ISOLATION_AUTO, DriveOfficeRenditionSettings::ISOLATION_SAME_UID] as $isolation) {
            putenv(static::SECRET_VARIABLE_NAME . '=' . static::SECRET_VALUE);
            $_ENV[static::SECRET_VARIABLE_NAME] = static::SECRET_VALUE;
            $_SERVER[static::SECRET_VARIABLE_NAME] = static::SECRET_VALUE;
            $driveConverterRun = $this->runFakeConverter($this->buildSettings($isolation), false);
            $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
            $converterEnvironment = (string)file_get_contents($this->workingDirectory . '/out/env');
            $this->assertStringNotContainsString(static::SECRET_VALUE, $converterEnvironment, $isolation);
            $variableNames = [];
            foreach (array_filter(explode("\n", $converterEnvironment)) as $environmentLine) {
                $variableNames[] = explode('=', $environmentLine, 2)[0];
            }
            $unexpectedVariableNames = array_diff($variableNames, ['PATH', 'HOME', 'TMPDIR', 'LANG'], static::SHELL_VARIABLE_NAMES);
            $this->assertSame([], array_values($unexpectedVariableNames), $isolation . ': only PATH, HOME, TMPDIR and LANG reach the converter');
            IsolatedProcess::removeWorkingDirectory((string)$this->workingDirectory);
        }
    }

    public function testTheConverterInheritsNoDescriptorOfTheWorker(): void
    {
        $this->requireLinuxProcesses();
        $openFileDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-open-file');
        $openFilePath = $openFileDirectory . '/worker-secret-file';
        // PHP opens files (and sockets) without close-on-exec: a child would inherit them
        $openFileHandle = fopen($openFilePath, 'w');
        try {
            foreach ([DriveOfficeRenditionSettings::ISOLATION_AUTO, DriveOfficeRenditionSettings::ISOLATION_SAME_UID] as $isolation) {
                $driveOfficeRenditionSettings = $this->buildSettings($isolation);
                if ($this->getDriveConverterIsolationService()->findRunnerBinary($driveOfficeRenditionSettings) === null) {
                    $this->markTestSkipped('No converter runner at ' . DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY . ': the runner closes inherited descriptors. Run the suite inside the image.');
                }
                $driveConverterRun = $this->runFakeConverter($driveOfficeRenditionSettings, false);
                $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
                $converterDescriptors = (string)file_get_contents($this->workingDirectory . '/out/fds');
                $this->assertNotSame('', trim($converterDescriptors), $isolation . ': the fake converter listed its descriptors');
                $this->assertStringNotContainsString('worker-secret-file', $converterDescriptors, $isolation . ': a file the worker holds open never reaches the converter');
                $this->assertStringNotContainsString(DriveConverterIsolationService::LOCK_FILE_NAME, $converterDescriptors, $isolation . ': the converter lock never reaches the converter');
                IsolatedProcess::removeWorkingDirectory((string)$this->workingDirectory);
            }
        } finally {
            fclose($openFileHandle);
            IsolatedProcess::removeWorkingDirectory($openFileDirectory);
        }
    }

    public function testTheConverterLockIsAPrivateFileOfTheWorker(): void
    {
        $lockDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-lock');
        try {
            $driveConverterIsolationService = $this->getDriveConverterIsolationService();
            $lockHandle = $driveConverterIsolationService->acquireConverterLockInDirectory($lockDirectory);
            $lockFilePath = $lockDirectory . '/' . DriveConverterIsolationService::LOCK_FILE_NAME;
            $this->assertSame(0600, fileperms($lockFilePath) & 0777, 'the converter uid can neither open nor hold the lock');
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);

            // a lock file that is a link (planted in a shared temp directory) is refused, never followed
            unlink($lockFilePath);
            touch($lockDirectory . '/elsewhere');
            symlink($lockDirectory . '/elsewhere', $lockFilePath);
            $this->expectException(DriveOfficeRenditionFailedException::class);
            $driveConverterIsolationService->acquireConverterLockInDirectory($lockDirectory);
        } finally {
            IsolatedProcess::removeWorkingDirectory($lockDirectory);
        }
    }

    public function testJobDirectoriesADeadWorkerLeftAreClosed(): void
    {
        if (!function_exists('posix_getegid')) {
            $this->markTestSkipped('Needs posix.');
        }
        $temporaryDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-temp');
        try {
            $converterGid = (int)filegroup($temporaryDirectory);
            foreach (['ddd-office-render-stale', 'ddd-office-render-current', 'other-directory'] as $directoryName) {
                mkdir($temporaryDirectory . '/' . $directoryName . '/in', 0700, true);
                file_put_contents($temporaryDirectory . '/' . $directoryName . '/in/source.docx', 'someone else\'s document');
                chmod($temporaryDirectory . '/' . $directoryName, 02770);
            }
            $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['converterRunnerBinary' => null]);
            $staleDirectoryCount = $this->getDriveConverterIsolationService()->closeStaleConverterJobDirectories(
                $driveOfficeRenditionSettings,
                $temporaryDirectory,
                $temporaryDirectory . '/ddd-office-render-current',
                $converterGid
            );
            $this->assertSame(1, $staleDirectoryCount);
            $this->assertDirectoryDoesNotExist($temporaryDirectory . '/ddd-office-render-stale', 'the next converter never reads a dead job\'s document');
            $this->assertDirectoryExists($temporaryDirectory . '/ddd-office-render-current', 'the current job keeps its directory');
            $this->assertDirectoryExists($temporaryDirectory . '/other-directory', 'only the job directories of conversions');
        } finally {
            IsolatedProcess::removeWorkingDirectory($temporaryDirectory);
        }
    }

    public function testTheWorkerNeverFollowsALinkTheConverterLeftInPlaceOfItsOutput(): void
    {
        $jobDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-output');
        try {
            mkdir($jobDirectory . '/elsewhere');
            file_put_contents($jobDirectory . '/elsewhere/source.pdf', '%PDF-1.4 a file of the worker');
            symlink($jobDirectory . '/elsewhere', $jobDirectory . '/out');
            $driveOfficeRenditionsService = $this->getDriveOfficeRenditionsService();
            try {
                $driveOfficeRenditionsService->requirePdfOutput($jobDirectory . '/out/source.pdf');
                $this->fail('a linked output directory must be refused');
            } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
                $this->assertSame(DriveOfficeRenditionsService::FAILURE_CONVERSION, $driveOfficeRenditionFailedException->reasonCode);
            }
            unlink($jobDirectory . '/out');
            mkdir($jobDirectory . '/out');
            link($jobDirectory . '/elsewhere/source.pdf', $jobDirectory . '/out/source.pdf');
            try {
                $driveOfficeRenditionsService->requirePdfOutput($jobDirectory . '/out/source.pdf');
                $this->fail('a hard-linked output must be refused');
            } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
                $this->assertSame(DriveOfficeRenditionsService::FAILURE_CONVERSION, $driveOfficeRenditionFailedException->reasonCode);
            }
            unlink($jobDirectory . '/out/source.pdf');
            file_put_contents($jobDirectory . '/out/source.pdf', '%PDF-1.4 the converter\'s output');
            $driveOfficeRenditionsService->requirePdfOutput($jobDirectory . '/out/source.pdf');
        } finally {
            IsolatedProcess::removeWorkingDirectory($jobDirectory);
        }
    }

    protected function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $driveOfficeRenditionsService;
    }

    protected function requireLinuxProcesses(): void
    {
        if (!is_dir('/proc/self') || !function_exists('posix_getuid')) {
            $this->markTestSkipped('Needs Linux processes (/proc, posix): run the suite on Linux or inside the image.');
        }
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            $this->markTestSkipped('Needs setsid (util-linux) for the fake converter\'s escaping child.');
        }
    }

    protected function buildSettings(string $isolation, bool $withRunner = true): DriveOfficeRenditionSettings
    {
        $renditionsConfig = [
            'enabled' => true,
            'binary' => $this->writeFakeConverter(),
            'timeoutSeconds' => 30,
            'isolation' => $isolation,
        ];
        if (!$withRunner) {
            $renditionsConfig['converterRunnerBinary'] = null;
        }
        return DriveOfficeRenditionSettings::fromArray($renditionsConfig);
    }

    /**
     * The fake converter: writes its uid, its environment and what it can read of the worker's environment into
     * `out/`, starts a child that leaves its session (setsid) and sleeps, then writes a PDF and exits 0. With
     * `$isTraceless` the child also leaves the working directory and drops its environment.
     */
    protected function runFakeConverter(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, bool $isTraceless): DriveConverterRun
    {
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-test');
        mkdir($this->workingDirectory . '/out', 0700);
        $escapeCommand = $isTraceless
            ? 'setsid env -i /bin/sh -c "cd / && echo \$\$ > \$1 && exec sleep 300" sh "$HOME/out/escaped.pid"'
            : 'setsid /bin/sh -c "echo \$\$ > \$1 && exec sleep 300" sh "$HOME/out/escaped.pid"';
        return $this->getDriveConverterIsolationService()->runConverter(
            $driveOfficeRenditionSettings,
            $this->workingDirectory,
            $driveOfficeRenditionSettings->binary,
            [(string)getmypid(), $isTraceless ? 'traceless' : 'traced', $escapeCommand]
        );
    }

    protected function writeFakeConverter(): string
    {
        if ($this->scriptDirectory === null) {
            $this->scriptDirectory = IsolatedProcess::createWorkingDirectory('converter-isolation-script');
            // the converter uid executes the script: the directory and the script are world-readable
            chmod($this->scriptDirectory, 0755);
            $scriptPath = $this->scriptDirectory . '/fake-converter';
            file_put_contents($scriptPath, <<<'SCRIPT'
                #!/bin/sh
                # $1 the worker's pid, $2 traced|traceless, $3 the command that starts the escaping child
                out="$HOME/out"
                id -u > "$out/uid"
                env > "$out/env"
                cat "/proc/$1/environ" > "$out/worker-environ" 2>/dev/null || true
                for descriptor in /proc/$$/fd/*; do readlink "$descriptor"; done > "$out/fds" 2>/dev/null || true
                sh -c "$3" sh </dev/null >/dev/null 2>&1 &
                waited=0
                while [ ! -s "$out/escaped.pid" ] && [ "$waited" -lt 100 ]; do sleep 0.05; waited=$((waited + 1)); done
                printf '%%PDF-1.4 fake' > "$out/source.pdf"
                exit 0
                SCRIPT);
            chmod($scriptPath, 0755);
        }
        return $this->scriptDirectory . '/fake-converter';
    }

    protected function assertEscapedChildIsGone(string $label = ''): void
    {
        $escapedProcessId = (int)trim((string)@file_get_contents($this->workingDirectory . '/out/escaped.pid'));
        $this->assertGreaterThan(0, $escapedProcessId, $label . ': the fake converter started its escaping child');
        $this->assertFalse($this->getDriveConverterIsolationService()->isProcessRunning($escapedProcessId), $label . ': the child that left its session is killed after the job');
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }
}

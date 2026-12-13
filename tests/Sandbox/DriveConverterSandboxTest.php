<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Sandbox;

use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterRun;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterSandboxRequest;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDriveServer\Support\SandboxTestDriveOfficeRenditionsService;
use DDD\Tests\CloudDriveServer\Support\OpenDocumentFixture;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\SmallAddressSpaceDriveTextMergeService;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Tests\CloudDriveServer\Support\DrivePdfFixtures;
use DDD\Tests\CloudDriveServer\Support\FakeToolsDriveOcrService;
use DDD\Tests\CloudDriveServer\Support\OcrTestDriveDocumentTextService;
use PHPUnit\Framework\TestCase;

/**
 * What the converter sandbox enforces (docs/operations.md › Converter isolation; plan tests R-D1, R-D2, R-D5, R-D6): a
 * job sees only its own processes and files, has no network and no writable mount but its /tmp, holds no SysV IPC
 * object or memfd (the seccomp program), leaves no IPC object
 * for the next tenant's job, ends at its time, memory, file size, scratch, process and output limits (a merge at its
 * own address space), a document's macros, linked pictures and linked files are not run or read, and LibreOffice and
 * git work inside it. Needs Linux,
 * bubblewrap and a container that allows user namespaces and an unmasked /proc; runs in the image's base stage:
 *
 *   tests/Sandbox/run-in-image.sh
 *
 * Gated: DDD_CLOUDDRIVE_SERVER_TEST_SANDBOX=1 (without it every test skips; with it a sandbox that cannot run fails).
 */
class DriveConverterSandboxTest extends TestCase
{
    public const string SANDBOX_TEST_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_SANDBOX';

    protected TenantFileFixture $tenantFileFixture;

    /** @var string[] Directories a test made outside a tenant's own temp directory */
    protected array $createdDirectories = [];

    protected function setUp(): void
    {
        if (getenv(static::SANDBOX_TEST_VARIABLE) !== '1') {
            $this->markTestSkipped('set ' . static::SANDBOX_TEST_VARIABLE . '=1 and run tests/Sandbox/run-in-image.sh');
        }
        DriveConverterIsolationService::resetProbedConverterIdentities();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.enabled', true);
    }

    protected function tearDown(): void
    {
        if (!isset($this->tenantFileFixture)) {
            return;
        }
        foreach ($this->createdDirectories as $createdDirectory) {
            IsolatedProcess::removeWorkingDirectory($createdDirectory);
        }
        $this->tenantFileFixture->uninstall();
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        DriveConverterIsolationService::resetProbedConverterIdentities();
    }

    public function testTheSandboxRunsInThisContainer(): void
    {
        $this->assertNull($this->getDriveConverterIsolationService()->findSandboxRuntimeProblem());
        $this->enterTenant('tenant-a');
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        $this->assertTrue($driveOfficeRenditionsService->getSettings()->enabled, 'multi-tenant renditions are on with the sandbox');
    }

    /** R-D1 and R-D5: own processes and files only, no secret, no network, nothing outlives the job */
    public function testAJobSeesOnlyItsOwnProcessesAndFilesAndHasNoNetwork(): void
    {
        $hostListener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertNotFalse($hostListener, 'a listener of the host stands in for clamd, a database and the store');
        $hostPort = (int)substr((string)strrchr((string)stream_socket_get_name($hostListener, false), ':'), 1);
        // tenant b's job, running beside it in the same pod
        $otherJobDirectory = DriveTenantContextService::instance()->getTenantTemporaryDirectory('tenant-b') . '/' . getmypid() . '/ddd-office-render-other';
        mkdir($otherJobDirectory, 0700, true);
        $this->createdDirectories[] = dirname($otherJobDirectory, 2);
        file_put_contents($otherJobDirectory . '/source.docx', 'tenant-b-document');
        $tenantSecretPath = $this->findAnySecretFile();
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        file_put_contents($jobWorkingDirectory . '/probe.php', <<<'PHP'
            <?php
            [, $otherJobFile, $secretFile, $hostPort, $jobDirectory] = $argv;
            exec('setsid sleep 300 > /dev/null 2>&1 &');
            $processIds = array_values(array_filter(scandir('/proc'), 'ctype_digit'));
            $routes = array_slice(file('/proc/net/route') ?: [], 1);
            echo json_encode([
                'processCount' => count($processIds),
                'otherJobVisible' => file_exists(dirname($otherJobFile)),
                'otherJobReadable' => @file_get_contents($otherJobFile) !== false,
                'secretReadable' => @file_get_contents($secretFile) !== false,
                'hostConnected' => @stream_socket_client('tcp://127.0.0.1:' . $hostPort, $errorCode, $errorMessage, 2) !== false,
                'externalConnected' => @stream_socket_client('tcp://1.1.1.1:53', $errorCode, $errorMessage, 2) !== false,
                'routeCount' => count($routes),
                'jobWritable' => @file_put_contents($jobDirectory . '/written-by-the-converter', 'x') !== false,
                'writableMounts' => array_values(array_filter(['/', '/dev', '/dev/shm', '/usr', '/proc'], fn(string $directory): bool => @file_put_contents(rtrim($directory, '/') . '/written-by-the-converter', 'x') !== false || @mkdir(rtrim($directory, '/') . '/created-by-the-converter'))),
                'tmpWritable' => @file_put_contents('/tmp/written-by-the-converter', 'x') !== false,
                'environmentNames' => array_keys(getenv()),
            ]);
            PHP);
        $driveConverterRun = $this->runInSandbox($jobWorkingDirectory, 'php', [$jobWorkingDirectory . '/probe.php', $otherJobDirectory . '/source.docx', $tenantSecretPath, (string)$hostPort, $jobWorkingDirectory]);
        fclose($hostListener);

        $this->assertSame(0, $driveConverterRun->exitCode, $driveConverterRun->output);
        $probeResult = json_decode($driveConverterRun->standardOutput, true);
        $this->assertIsArray($probeResult, $driveConverterRun->standardOutput . ' ' . $driveConverterRun->output);
        $this->assertLessThan(8, $probeResult['processCount'], 'only the job\'s own processes in its /proc');
        $this->assertFalse($probeResult['otherJobVisible'], 'another tenant\'s job directory does not exist for the converter');
        $this->assertFalse($probeResult['otherJobReadable']);
        $this->assertFalse($probeResult['secretReadable'], 'no tenant secret');
        $this->assertFalse($probeResult['hostConnected'], 'no socket to anything of the host (clamd, a database, the store)');
        $this->assertFalse($probeResult['externalConnected']);
        $this->assertSame(0, $probeResult['routeCount'], 'no route (loopback down on runc, up under gVisor: its own)');
        $this->assertFalse($probeResult['jobWritable'], 'the job directory is read-only for the converter');
        $this->assertFileDoesNotExist($jobWorkingDirectory . '/written-by-the-converter');
        $this->assertSame([], $probeResult['writableMounts'], 'no writable mount beside /tmp: the root and /dev are read-only, /dev/shm has no tmpfs of its own');
        $this->assertTrue($probeResult['tmpWritable'], 'the job\'s scratch');
        $this->assertSame([], array_values(array_filter($probeResult['environmentNames'], fn(string $name): bool => !in_array($name, ['PATH', 'HOME', 'TMPDIR', 'LANG', 'PWD', 'SHLVL', '_'], true))), 'no variable of the worker');
        $this->assertSame([], $this->findHostProcessIdsRunning("sleep\0" . '300'), 'the process that left its session ended with the job');
    }

    /** R-D6: SysV objects of tenant a's job do not exist for tenant b's next job of the same uid in the same pod */
    public function testTheNextTenantsJobFindsNoIpcObjectOfTheJobBefore(): void
    {
        $this->enterTenant('tenant-a');
        $firstJobDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        // the namespace alone: this job runs without the seccomp program (which refuses the objects, see below)
        $unfilteredSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => DriveOfficeRenditionSettings::ISOLATION_SANDBOX, 'sandboxSeccompProgramPath' => '']);
        $firstRun = $this->getDriveConverterIsolationService()->runConverterInSandbox(
            $unfilteredSettings,
            $firstJobDirectory,
            'sh',
            ['-c', 'ipcmk -M 4096 -p 0666 >/dev/null && ipcmk -Q -p 0666 >/dev/null && ipcmk -S 1 -p 0666 >/dev/null && ipcs -a | grep -c "^0x"'],
            30,
            false,
            DriveConverterSandboxRequest::create(16 * 1024 * 1024, 1048576)
        );
        $this->assertSame(0, $firstRun->exitCode, $firstRun->output);
        $this->assertSame('3', trim($firstRun->standardOutput), 'the first job created its objects');
        DriveTenantContextService::instance()->leaveTenant();

        $this->enterTenant('tenant-b');
        $nextJobDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $nextRun = $this->runInSandbox($nextJobDirectory, 'sh', ['-c', 'ipcs -a | grep -c "^0x"; cat /proc/sysvipc/shm /proc/sysvipc/msg /proc/sysvipc/sem | grep -vc "key"']);
        $this->assertSame(['0', '0'], preg_split('/\s+/', trim($nextRun->standardOutput)), 'nothing of tenant a\'s job: ' . $nextRun->output);
    }

    /**
     * A job holds no memory outside its limits: SysV shared memory, message queues and semaphores (kernel memory that
     * no address space, RSS or tmpfs counts, still held after the job detached it) and memfd_create are refused by the
     * sandbox's seccomp program; the probe finds it in force
     */
    public function testAJobCannotHoldMemoryThroughSysvIpcOrMemfd(): void
    {
        $this->assertFileExists(DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, 'the image ships the program');
        $this->assertNull($this->getDriveConverterIsolationService()->findSandboxRuntimeProblem());
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $driveConverterRun = $this->runInSandbox($jobWorkingDirectory, 'sh', ['-c', <<<'SH'
            for kind in -M -Q -S; do
                if [ "$kind" = -S ]; then size=1; else size=1073741824; fi
                if [ "$kind" = -Q ]; then ipcmk -Q 2>&1; else ipcmk "$kind" "$size" 2>&1; fi
            done
            perl -MPOSIX -e 'my $name = "job"; my $number = {x86_64 => 319, aarch64 => 279}->{(POSIX::uname())[4]}; my $descriptor = syscall($number, $name, 0); print "memfd_create: ", ($descriptor < 0 ? "refused: $!" : "allowed"), "\n";'
            ipcs -a | grep -c "^0x" || true
            SH]);
        $output = $driveConverterRun->standardOutput;
        $this->assertSame(3, substr_count($output, 'Operation not permitted') - substr_count($output, 'memfd_create: refused'), 'shared memory, message queue and semaphore set refused: ' . $output);
        $this->assertStringContainsString('memfd_create: refused: Operation not permitted', $output);
        $this->assertStringEndsWith("0\n", $output, 'no SysV object exists');
    }

    /**
     * No job gets a user namespace of its own (and with it capabilities there): unshare and clone with CLONE_NEWUSER
     * answer EPERM, clone3 ENOSYS (the C library then uses clone); forks and threads keep working
     */
    public function testAJobCannotCreateAUserNamespace(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $driveConverterRun = $this->runInSandbox($jobWorkingDirectory, 'sh', ['-c', <<<'SH'
            unshare --user true 2>&1 || true
            perl -MPOSIX -e 'my %numbers = (x86_64 => [56, 435], aarch64 => [220, 435]); my ($clone, $clone3) = @{$numbers{(POSIX::uname())[4]}}; my $child = syscall($clone, 0x10000000 | 17, 0, 0, 0, 0); if ($child == 0) { POSIX::_exit(0); } print "clone NEWUSER: ", ($child < 0 ? "refused: $!" : "allowed"), "\n"; waitpid($child, 0) if $child > 0; my $result = syscall($clone3, 0, 0); print "clone3: ", ($result < 0 ? "refused: " . ($! + 0 == POSIX::ENOSYS ? "ENOSYS" : $!) : "allowed"), "\n";'
            (true) && echo "fork: ok"
            SH]);
        $output = $driveConverterRun->standardOutput;
        $this->assertStringContainsString('unshare failed: Operation not permitted', $output, $output);
        $this->assertStringContainsString('clone NEWUSER: refused: Operation not permitted', $output, $output);
        $this->assertStringContainsString('clone3: refused: ENOSYS', $output, $output);
        $this->assertStringContainsString('fork: ok', $output, $output);
    }

    /** The probe requires an explicit refusal: without the program, or without the tool that asks, it fails */
    public function testTheSeccompProbeAcceptsOnlyAnExplicitRefusal(): void
    {
        $this->enterTenant('tenant-a');
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $cases = [
            'with the program' => [DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, ''],
            'without the program' => ['', ''],
            'without ipcmk' => [DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, 'ipcmk() { return 127; }; '],
            'without perl' => [DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, 'perl() { return 127; }; '],
            'without unshare' => [DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH, 'unshare() { return 127; }; '],
        ];
        $exitCodesByCase = [];
        foreach ($cases as $case => [$seccompProgramPath, $scriptPrefix]) {
            $jobWorkingDirectory = $driveConverterIsolationService->createJobWorkingDirectory('sandbox-probe');
            try {
                $exitCodesByCase[$case] = $driveConverterIsolationService->runConverterInSandbox(
                    DriveOfficeRenditionSettings::fromArray(['isolation' => DriveOfficeRenditionSettings::ISOLATION_SANDBOX, 'sandboxSeccompProgramPath' => $seccompProgramPath]),
                    $jobWorkingDirectory,
                    'sh',
                    ['-c', $scriptPrefix . DriveConverterIsolationService::SANDBOX_PROBE_SECCOMP_SCRIPT],
                    30,
                    false,
                    DriveConverterSandboxRequest::create(1024 * 1024, 1024)
                )->exitCode;
            } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
                $this->assertStringContainsString('the seccomp program does not refuse', $driveOfficeRenditionFailedException->getMessage(), $case);
                $exitCodesByCase[$case] = 'refused by the probe';
            }
        }
        $this->assertSame(
            ['with the program' => 0, 'without the program' => 'refused by the probe', 'without ipcmk' => 'refused by the probe', 'without perl' => 'refused by the probe', 'without unshare' => 'refused by the probe'],
            $exitCodesByCase
        );
    }

    /**
     * The mount check reads the arguments the job's command really carries: those of the network namespace mode Core
     * chose, in the command line of the process it built (`unshare --user --map-user … --net` before bubblewrap in the
     * preferred mode, needing util-linux 2.36.1)
     */
    public function testTheMountCheckReadsTheArgumentsOfTheBuiltCommand(): void
    {
        $this->assertMatchesRegularExpression('/util-linux 2\.(3[6-9]|[4-9][0-9])/', (string)shell_exec('unshare --version'), 'unshare --map-user needs util-linux 2.36.1');
        $this->enterTenant('tenant-a');
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $jobWorkingDirectory = $driveConverterIsolationService->createJobWorkingDirectory('office-render');
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['isolation' => DriveOfficeRenditionSettings::ISOLATION_SANDBOX]);
        $driveConverterSandboxRequest = DriveConverterSandboxRequest::create(16 * 1024 * 1024, 1048576);
        $isolatedSandboxSettings = $driveConverterIsolationService->buildSandboxSettings($driveOfficeRenditionSettings, $jobWorkingDirectory, $driveConverterSandboxRequest);
        $isolatedSandboxProcess = IsolatedProcess::createSandboxed('true', [], $jobWorkingDirectory, $isolatedSandboxSettings);
        try {
            $checkedArguments = DriveConverterIsolationService::buildSandboxBubblewrapArguments($jobWorkingDirectory, $isolatedSandboxSettings, $isolatedSandboxProcess->networkNamespaceMode);
            $commandLine = $isolatedSandboxProcess->process->getCommandLine();
            $this->assertStringContainsString(implode(' ', array_map('escapeshellarg', $checkedArguments)), $commandLine, 'the checked arguments are the command\'s');
            $this->assertNull(DriveConverterIsolationService::findWritableMountProblem($checkedArguments, $driveConverterSandboxRequest->scratchBytes));
            if ($isolatedSandboxProcess->networkNamespaceMode === IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE) {
                $this->assertMatchesRegularExpression("/'--user' '--map-user=\\d+' '--map-group=\\d+' '--net' '--'/", $commandLine);
            }
        } finally {
            $isolatedSandboxProcess->removeSandboxInfoFile();
        }
        foreach (DriveConverterIsolationService::SANDBOX_NETWORK_NAMESPACE_MODES as $networkNamespaceMode) {
            $this->assertNull(
                DriveConverterIsolationService::findWritableMountProblem(DriveConverterIsolationService::buildSandboxBubblewrapArguments($jobWorkingDirectory, $isolatedSandboxSettings, $networkNamespaceMode), $driveConverterSandboxRequest->scratchBytes),
                $networkNamespaceMode
            );
        }
    }

    public function testAJobEndsAtItsTimeLimit(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $startedAt = microtime(true);
        $driveConverterRun = $this->runInSandbox($jobWorkingDirectory, 'sleep', ['60'], 2);
        $this->assertContains($driveConverterRun->exitCode, [124, 137]);
        $this->assertLessThan(15, microtime(true) - $startedAt);
    }

    public function testAJobEndsAtItsMemoryLimit(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $driveConverterRun = $this->runInSandbox(
            $jobWorkingDirectory,
            'php',
            ['-d', 'memory_limit=-1', '-r', 'echo strlen(str_repeat("x", 768 * 1024 * 1024)) > 0 ? "allocated" : "";'],
            30,
            ['addressSpaceBytes' => 256 * 1024 * 1024]
        );
        $this->assertStringNotContainsString('allocated', $driveConverterRun->standardOutput);
        $this->assertNotSame(0, $driveConverterRun->exitCode);
    }

    public function testAJobEndsAtItsFileSizeScratchAndProcessLimits(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $fileSizeRun = $this->runInSandbox($jobWorkingDirectory, 'sh', ['-c', 'head -c 2097152 /dev/zero > /tmp/large; echo $?'], 30, ['maxFileBytes' => 1048576]);
        $this->assertNotSame('0', trim($fileSizeRun->standardOutput), 'a file above maxFileBytes is cut');

        $scratchDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $scratchRun = $this->runInSandbox($scratchDirectory, 'sh', ['-c', 'head -c 4194304 /dev/zero > /tmp/large 2>/dev/null; echo $?; stat -c %s /tmp/large'], 30, [], 2 * 1024 * 1024);
        [$scratchStatus, $scratchBytes] = preg_split('/\s+/', trim($scratchRun->standardOutput));
        $this->assertNotSame('0', $scratchStatus, 'the scratch is full at its size');
        $this->assertLessThanOrEqual(2 * 1024 * 1024, (int)$scratchBytes);

        $processDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $processRun = $this->runInSandbox($processDirectory, 'sh', ['-c', 'started=0; i=0; while [ $i -lt 40 ]; do if sleep 5 2>/dev/null & then started=$((started+1)); fi; i=$((i+1)); done; echo $started'], 30, ['maxProcesses' => 16]);
        $this->assertLessThan(40, (int)trim($processRun->standardOutput), 'the processes stop at maxProcesses: ' . $processRun->output);
    }

    public function testAnOutputAboveItsCapStopsTheJob(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        try {
            $this->runInSandbox($jobWorkingDirectory, 'sh', ['-c', 'head -c 4194304 /dev/zero'], 30, [], 16 * 1024 * 1024, 1048576);
            $this->fail('an output above its cap is refused');
        } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
            $this->assertSame(DriveOfficeRenditionsService::FAILURE_TOO_LARGE, $driveOfficeRenditionFailedException->reasonCode);
        }
        $this->assertLessThanOrEqual(1048576, (int)filesize($jobWorkingDirectory . '/' . DriveConverterIsolationService::SANDBOX_STANDARD_OUTPUT_FILE_NAME));
    }

    public function testLibreOfficeRendersADocumentInTheSandbox(): void
    {
        $this->enterTenant('tenant-a');
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        $jobWorkingDirectory = $driveConverterIsolationService->createJobWorkingDirectory('office-render');
        mkdir($jobWorkingDirectory . '/in', 0700);
        $sourceFilePath = $jobWorkingDirectory . '/in/source.docx';
        $this->writeDocx($sourceFilePath, 'Rendered in the sandbox');
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromConfig();
        $this->assertSame(DriveOfficeRenditionSettings::ISOLATION_SANDBOX, $driveOfficeRenditionSettings->isolation);

        $renditionFilePath = (new SandboxTestDriveOfficeRenditionsService())->convertDocumentToPdf($driveOfficeRenditionSettings, $jobWorkingDirectory, $sourceFilePath, 'docx');

        $this->assertSame($jobWorkingDirectory . '/' . DriveConverterIsolationService::SANDBOX_STANDARD_OUTPUT_FILE_NAME, $renditionFilePath);
        $this->assertSame('%PDF-', file_get_contents($renditionFilePath, false, null, 0, 5));
        $this->assertDirectoryDoesNotExist($jobWorkingDirectory . '/out', 'nothing written into the job directory');
        $this->assertSame(['.sandbox-standard-output', 'in', 'profile'], array_values(array_diff(scandir($jobWorkingDirectory), ['.', '..'])));
    }

    public function testTextMergesRunInTheSandbox(): void
    {
        $this->enterTenant('tenant-a');
        /** @var DriveTextMergeService $driveTextMergeService */
        $driveTextMergeService = DDDService::instance()->getService(DriveTextMergeService::class);
        $mergedResult = $driveTextMergeService->mergeTexts("one\ntwo\nthree\n", "one changed\ntwo\nthree\n", "one\ntwo\nthree changed\n");
        $this->assertSame(DriveTextMergeResult::OUTCOME_MERGED, $mergedResult->outcome);
        $this->assertSame("one changed\ntwo\nthree changed\n", $mergedResult->mergedText);
        $conflictResult = $driveTextMergeService->mergeTexts("one\n", "mine\n", "theirs\n");
        $this->assertSame(DriveTextMergeResult::OUTCOME_CONFLICT, $conflictResult->outcome);
        $this->assertStringContainsString('<<<<<<< mine', (string)$conflictResult->conflictText);
    }

    /** R-D2: a document's own macro never runs, its load event included */
    public function testADocumentMacroDoesNotRun(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->createJobWithInputDirectory();
        OpenDocumentFixture::writeDocumentWithLoadMacro($jobWorkingDirectory . '/in/source.odt', 'Text before any macro');

        $exportedText = (new SandboxTestDriveOfficeRenditionsService())->convertDocumentToText(DriveOfficeRenditionSettings::fromConfig(), $jobWorkingDirectory, $jobWorkingDirectory . '/in/source.odt', 'odt');

        $this->assertStringContainsString('Text before any macro', $exportedText);
        $this->assertStringNotContainsString(OpenDocumentFixture::MACRO_MARKER, $exportedText);
        $this->assertSame('%PDF-', $this->renderPdfHead($jobWorkingDirectory . '/in/source.odt'), 'the document renders, without its macro');
    }

    /** R-D2: a picture linked from a URL is never fetched (no network, no link loaded) and the document still renders */
    public function testALinkedPictureIsNotFetched(): void
    {
        $containerAddress = gethostbyname(gethostname());
        $hostListener = stream_socket_server('tcp://0.0.0.0:0', $errorCode, $errorMessage);
        $this->assertNotFalse($hostListener);
        $hostPort = (int)substr((string)strrchr((string)stream_socket_get_name($hostListener, false), ':'), 1);
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->createJobWithInputDirectory();
        $linkedUrls = ['http://127.0.0.1:' . $hostPort . '/picture.png', 'http://' . $containerAddress . ':' . $hostPort . '/picture.png'];
        foreach ($linkedUrls as $linkedUrlIndex => $linkedUrl) {
            OpenDocumentFixture::writeDocumentWithLinkedPicture($jobWorkingDirectory . '/in/linked-' . $linkedUrlIndex . '.odt', 'Text with a linked picture', $linkedUrl);
            $this->assertSame('%PDF-', $this->renderPdfHead($jobWorkingDirectory . '/in/linked-' . $linkedUrlIndex . '.odt'));
        }
        stream_set_blocking($hostListener, false);
        $this->assertFalse(@stream_socket_accept($hostListener, 0), 'no connection reached the host: ' . implode(', ', $linkedUrls));
        fclose($hostListener);
    }

    /** R-D2: a section linked from a local file keeps its stored text; another tenant's file is not even there */
    public function testALinkedLocalFileIsNotRead(): void
    {
        $otherTenantFile = DriveTenantContextService::instance()->getTenantTemporaryDirectory('tenant-b') . '/' . getmypid() . '/other-tenant.txt';
        mkdir(dirname($otherTenantFile), 0700, true);
        $this->createdDirectories[] = dirname($otherTenantFile, 2);
        file_put_contents($otherTenantFile, 'OTHER-TENANT-CONTENT');
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->createJobWithInputDirectory();
        // a file the converter can see (the job's own, read-only) and one it cannot (another tenant's)
        file_put_contents($jobWorkingDirectory . '/in/visible.txt', 'VISIBLE-FILE-CONTENT');
        $linkedFiles = ['visible' => $jobWorkingDirectory . '/in/visible.txt', 'other-tenant' => $otherTenantFile, 'passwd' => '/etc/passwd'];
        $renditionsService = new SandboxTestDriveOfficeRenditionsService();
        foreach ($linkedFiles as $linkedFileName => $linkedFilePath) {
            $sourceFilePath = $jobWorkingDirectory . '/in/' . $linkedFileName . '.odt';
            OpenDocumentFixture::writeDocumentWithLinkedSection($sourceFilePath, 'Text with a linked section', 'file://' . $linkedFilePath);
            $exportedText = $renditionsService->convertDocumentToText(DriveOfficeRenditionSettings::fromConfig(), $jobWorkingDirectory, $sourceFilePath, 'odt');
            $this->assertStringContainsString(OpenDocumentFixture::STORED_SECTION_TEXT, $exportedText, $linkedFileName . ': the stored text, never the file');
            $this->assertStringNotContainsString('VISIBLE-FILE-CONTENT', $exportedText, $linkedFileName);
            $this->assertStringNotContainsString('OTHER-TENANT-CONTENT', $exportedText, $linkedFileName);
            $this->assertStringNotContainsString('root:', $exportedText, $linkedFileName);
            IsolatedProcess::removeWorkingDirectory($jobWorkingDirectory . '/profile');
            @unlink($jobWorkingDirectory . '/' . DriveConverterIsolationService::SANDBOX_STANDARD_OUTPUT_FILE_NAME);
        }
    }

    /** R-D2: a spreadsheet is not recalculated on load: a cell that refers to a local file shows its stored result */
    public function testASpreadsheetsExternalReferenceIsNotRecalculated(): void
    {
        $this->enterTenant('tenant-a');
        $jobWorkingDirectory = $this->createJobWithInputDirectory();
        file_put_contents($jobWorkingDirectory . '/in/external.csv', "EXTERNAL-FILE-CONTENT\n");
        $sourceFilePath = $jobWorkingDirectory . '/in/source.ods';
        OpenDocumentFixture::writeSpreadsheetWithExternalReference($sourceFilePath, 'file://' . $jobWorkingDirectory . '/in/external.csv');

        $exportedText = (new SandboxTestDriveOfficeRenditionsService())->convertDocumentToText(DriveOfficeRenditionSettings::fromConfig(), $jobWorkingDirectory, $sourceFilePath, 'ods');

        $this->assertStringContainsString(OpenDocumentFixture::STORED_CELL_VALUE, $exportedText, 'the stored result, not recalculated (with recalculation: the file\'s content or Err:540)');
        $this->assertStringNotContainsString('EXTERNAL-FILE-CONTENT', $exportedText);
    }

    /** A merge's address space is capped through the merge itself: the largest texts need more than a small cap */
    public function testAMergeEndsAtItsAddressSpace(): void
    {
        $this->enterTenant('tenant-a');
        // the most lines MAX_MERGE_BYTES allows, changed on both sides in different halves (a clean merge of 2 MiB):
        // xdiff's worst case, measured at 768 MiB (docs/operations.md › Sandbox)
        $baseText = str_repeat("\n", DriveTextMergeService::MAX_MERGE_BYTES);
        $halfBytes = intdiv(DriveTextMergeService::MAX_MERGE_BYTES, 2);
        $mineText = str_replace("\n\n\n", "a\n\n", substr($baseText, 0, $halfBytes)) . substr($baseText, $halfBytes);
        $theirsText = substr($baseText, 0, $halfBytes) . str_replace("\n\n\n", "b\n\n", substr($baseText, $halfBytes));
        /** @var DriveTextMergeService $driveTextMergeService */
        $driveTextMergeService = DDDService::instance()->getService(DriveTextMergeService::class);
        $this->assertSame(DriveTextMergeResult::OUTCOME_MERGED, $driveTextMergeService->mergeTexts($baseText, $mineText, $theirsText)->outcome, 'MERGE_ADDRESS_SPACE_BYTES covers the measured worst case');
        $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, (new SmallAddressSpaceDriveTextMergeService())->mergeTexts($baseText, $mineText, $theirsText)->outcome, 'above its cap git ends: not mergeable');
    }

    protected function createJobWithInputDirectory(): string
    {
        $jobWorkingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        mkdir($jobWorkingDirectory . '/in', 0700);
        return $jobWorkingDirectory;
    }

    /** Renders a document of the job as a render job does, in a job directory of its own; the first bytes of the PDF */
    protected function renderPdfHead(string $sourceFilePath): string
    {
        $jobWorkingDirectory = $this->createJobWithInputDirectory();
        $extension = pathinfo($sourceFilePath, PATHINFO_EXTENSION);
        copy($sourceFilePath, $jobWorkingDirectory . '/in/source.' . $extension);
        $renditionFilePath = (new SandboxTestDriveOfficeRenditionsService())->convertDocumentToPdf(DriveOfficeRenditionSettings::fromConfig(), $jobWorkingDirectory, $jobWorkingDirectory . '/in/source.' . $extension, $extension);
        return (string)file_get_contents($renditionFilePath, false, null, 0, 5);
    }

    /**
     * @param string[] $arguments
     * @param array<string, int> $limitSettings officeRenditions limits for this run (internal test configuration)
     */
    protected function runInSandbox(
        string $jobWorkingDirectory,
        string $binary,
        array $arguments,
        int $timeoutSeconds = 30,
        array $limitSettings = [],
        int $scratchBytes = 16 * 1024 * 1024,
        int $maxOutputBytes = 1048576
    ): DriveConverterRun {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(array_merge(['isolation' => DriveOfficeRenditionSettings::ISOLATION_SANDBOX], $limitSettings));
        if (isset($limitSettings['addressSpaceBytes'])) {
            $driveOfficeRenditionSettings->addressSpaceBytes = $limitSettings['addressSpaceBytes'];
        }
        return $this->getDriveConverterIsolationService()->runConverter(
            $driveOfficeRenditionSettings,
            $jobWorkingDirectory,
            $binary,
            $arguments,
            $timeoutSeconds,
            isset($limitSettings['addressSpaceBytes']),
            false,
            DriveConverterSandboxRequest::create($scratchBytes, $maxOutputBytes)
        );
    }

    /**
     * Field case (mgamadeus/ddd 4.7.0): the second sandbox run in one working directory could not create its info file,
     * so pdftotext and then the OCR of every page failed. Two runs in one directory both run, and a scanned PDF of two
     * pages (pdftotext, then a render and tesseract per page: five runs) is read in the sandbox.
     */
    public function testSeveralSandboxRunsInOneWorkingDirectory(): void
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-runs');
        $this->createdDirectories[] = $workingDirectory;
        foreach ([1, 2] as $runNumber) {
            $process = IsolatedProcess::createSandboxed('true', [], $workingDirectory, null, 30)->process;
            $process->run();
            $this->assertTrue($process->isSuccessful(), 'run ' . $runNumber . ': ' . $process->getErrorOutput());
        }
        file_put_contents($workingDirectory . '/source.pdf', DrivePdfFixtures::buildScannedPdf(['Cover of the folder', 'The heat pump needs service']));
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        $driveContentIndexSettings->ocr->isEnabled = true;
        $ocrTestDriveDocumentTextService = new OcrTestDriveDocumentTextService(new FakeToolsDriveOcrService());
        $driveDocumentText = $ocrTestDriveDocumentTextService->readPdfTextWithOcrForTest($workingDirectory, $driveContentIndexSettings, true);
        $this->assertSame(DriveDocumentText::OCR_STATE_READ, $driveDocumentText->ocrState, (string)$driveDocumentText->toStoredJson());
        $this->assertStringContainsStringIgnoringCase('heat pump', $driveDocumentText->getJoinedText());
    }

    protected function enterTenant(string $tenantId): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant($tenantId));
    }

    /** A secret file of the tenant file's secrets (a database password) */
    protected function findAnySecretFile(): string
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tenantFileFixture->secretsRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile()) {
                $this->assertNotFalse(file_get_contents($fileInfo->getPathname()), 'readable by the worker');
                return $fileInfo->getPathname();
            }
        }
        $this->fail('the fixture wrote no secret file');
    }

    /** @return int[] host processes whose command line is exactly `$commandLine` (arguments separated by NUL) */
    protected function findHostProcessIdsRunning(string $commandLine): array
    {
        usleep(200000);
        $processIds = [];
        foreach (scandir('/proc') ?: [] as $procEntryName) {
            if (ctype_digit($procEntryName) && rtrim((string)@file_get_contents('/proc/' . $procEntryName . '/cmdline'), "\0") === $commandLine) {
                $processIds[] = (int)$procEntryName;
            }
        }
        return $processIds;
    }

    protected function writeDocx(string $filePath, string $text): void
    {
        $zipArchive = new \ZipArchive();
        $this->assertTrue($zipArchive->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zipArchive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zipArchive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zipArchive->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p></w:body></w:document>');
        $zipArchive->close();
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }
}

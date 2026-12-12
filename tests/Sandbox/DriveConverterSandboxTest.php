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
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * What the converter sandbox enforces (docs/operations.md › Converter isolation; plan tests R-D1, R-D5, R-D6): a job
 * sees only its own processes and files, has no network, leaves no IPC object for the next tenant's job, ends at its
 * time, memory, file size, scratch, process and output limits, and LibreOffice and git work inside it. Needs Linux,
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
        $this->assertSame(0, $probeResult['routeCount'], 'loopback only, no route');
        $this->assertFalse($probeResult['jobWritable'], 'the job directory is read-only for the converter');
        $this->assertFileDoesNotExist($jobWorkingDirectory . '/written-by-the-converter');
        $this->assertSame([], array_values(array_filter($probeResult['environmentNames'], fn(string $name): bool => !in_array($name, ['PATH', 'HOME', 'TMPDIR', 'LANG', 'PWD', 'SHLVL', '_'], true))), 'no variable of the worker');
        $this->assertSame([], $this->findHostProcessIdsRunning("sleep\0" . '300'), 'the process that left its session ended with the job');
    }

    /** R-D6: SysV objects of tenant a's job do not exist for tenant b's next job of the same uid in the same pod */
    public function testTheNextTenantsJobFindsNoIpcObjectOfTheJobBefore(): void
    {
        $this->enterTenant('tenant-a');
        $firstJobDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $firstRun = $this->runInSandbox($firstJobDirectory, 'sh', ['-c', 'ipcmk -M 4096 -p 0666 >/dev/null && ipcmk -Q -p 0666 >/dev/null && ipcmk -S 1 -p 0666 >/dev/null && ipcs -a | grep -c "^0x"']);
        $this->assertSame(0, $firstRun->exitCode, $firstRun->output);
        $this->assertSame('3', trim($firstRun->standardOutput), 'the first job created its objects');
        DriveTenantContextService::instance()->leaveTenant();

        $this->enterTenant('tenant-b');
        $nextJobDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('office-render');
        $nextRun = $this->runInSandbox($nextJobDirectory, 'sh', ['-c', 'ipcs -a | grep -c "^0x"; cat /proc/sysvipc/shm /proc/sysvipc/msg /proc/sysvipc/sem | grep -vc "key"']);
        $this->assertSame(['0', '0'], preg_split('/\s+/', trim($nextRun->standardOutput)), 'nothing of tenant a\'s job: ' . $nextRun->output);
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

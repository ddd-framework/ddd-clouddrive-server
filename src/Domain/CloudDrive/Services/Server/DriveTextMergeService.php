<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Merges\DriveCommandOutput;
use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveConverterSandboxRequest;
use DDD\Infrastructure\Services\Service;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Throwable;

/**
 * Three-way text merge with `git merge-file` (base, mine, theirs): non-overlapping changes merge, overlapping ones are
 * a conflict and nothing is merged. Binary content (a NUL byte, invalid UTF-8) and files above the size limit are
 * never merged. The runner merges in the sandbox the same way; this service serves merges on the server and tests.
 * With isolation `sandbox` (forced in multi-tenant mode) git runs in a sandbox of its own per merge
 * (DriveConverterIsolationService, SANDBOX); without the sandbox in this process every merge that needs git answers
 * NOT_MERGEABLE (the client keeps both versions), never an unsandboxed git.
 */
class DriveTextMergeService extends Service
{
    public const int MAX_MERGE_BYTES = 2 * 1024 * 1024;

    public const string GIT_BINARY = 'git';

    /** @var int Seconds one merge may take */
    public const int MERGE_TIMEOUT_SECONDS = 30;

    /** The tmpfs of a merge's sandbox: git writes nothing, the three texts are read from the read-only job directory */
    public const int MERGE_SANDBOX_SCRATCH_BYTES = 16 * 1024 * 1024;

    /** The largest merge result: the three texts and the conflict markers */
    public const int MAX_MERGE_OUTPUT_BYTES = 4 * self::MAX_MERGE_BYTES;

    /**
     * The address space of every process of a merge (`prlimit --as`). Measured in the image: three texts of
     * {@see MAX_MERGE_BYTES} with 2 Mi empty lines each (the most lines the size allows, xdiff's worst case) need
     * 768 MiB, 1 Mi one-character lines 448 MiB, ordinary text a few MiB. A merge above the cap ends with git's "Out of
     * memory" and answers NOT_MERGEABLE.
     */
    public const int MERGE_ADDRESS_SPACE_BYTES = 1024 * 1024 * 1024;

    /** The processes of a merge's sandbox (`prlimit --nproc`, per job: the sandbox's user namespace is its own) */
    public const int MERGE_SANDBOX_MAX_PROCESSES = 16;

    public function mergeTexts(string $baseText, string $mineText, string $theirsText): DriveTextMergeResult
    {
        $driveTextMergeResult = new DriveTextMergeResult();
        foreach ([$baseText, $mineText, $theirsText] as $text) {
            if (!$this->isMergeableText($text)) {
                $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
                return $driveTextMergeResult;
            }
        }
        if ($mineText === $theirsText) {
            $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_MERGED;
            $driveTextMergeResult->mergedText = $mineText;
            return $driveTextMergeResult;
        }
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromConfig();
        $driveConverterIsolationService = $this->getDriveConverterIsolationService();
        if ($driveOfficeRenditionSettings->isolation === DriveOfficeRenditionSettings::ISOLATION_SANDBOX
            && $driveConverterIsolationService->findSandboxProblem($driveOfficeRenditionSettings) !== null) {
            // the sandbox the isolation requires cannot run here: no merge, never an unsandboxed git
            $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
            return $driveTextMergeResult;
        }
        // multi-tenant: the three texts and the result are reserved before they are written (the pod's room, the free
        // space and a web process's tenant budget); a reservation or a write that fails is no merge, never an error
        $driveTenantContextService = $this->getDriveTenantContextService();
        $neededScratchBytes = strlen($baseText) + strlen($mineText) + strlen($theirsText) + static::MAX_MERGE_OUTPUT_BYTES;
        $isScratchReserved = false;
        $temporaryDirectory = null;
        try {
            $isScratchReserved = $driveTenantContextService->reserveScratchBytes($neededScratchBytes, $this->getDriveBlobsService()->findConfiguredScratchBytes() ?? PHP_INT_MAX);
            if (!$isScratchReserved) {
                $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
                return $driveTextMergeResult;
            }
            $temporaryDirectory = $driveConverterIsolationService->createJobWorkingDirectory('drive-merge');
            file_put_contents($temporaryDirectory . '/mine', $mineText);
            file_put_contents($temporaryDirectory . '/base', $baseText);
            file_put_contents($temporaryDirectory . '/theirs', $theirsText);
            $driveCommandOutput = $this->runMergeCommand($temporaryDirectory, $driveOfficeRenditionSettings);
            $mergedText = $driveCommandOutput->standardOutput;
            $exitCode = $driveCommandOutput->exitCode;
            if ($exitCode === 0) {
                $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_MERGED;
                $driveTextMergeResult->mergedText = $mergedText;
            } elseif ($exitCode > 0 && $exitCode < 124) {
                $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_CONFLICT;
                $driveTextMergeResult->conflictText = $mergedText;
                $driveTextMergeResult->conflictCount = $exitCode;
            } else {
                $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
            }
            return $driveTextMergeResult;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] text merge not run', ['reason' => $throwable::class . ': ' . mb_substr($throwable->getMessage(), 0, 500)]);
            $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
            return $driveTextMergeResult;
        } finally {
            if ($temporaryDirectory !== null) {
                IsolatedProcess::removeWorkingDirectory($temporaryDirectory);
            }
            if ($isScratchReserved) {
                $driveTenantContextService->releaseScratchBytes();
            }
        }
    }

    /**
     * `git merge-file -p` on the three files of the working directory, through the converter runner like an Office
     * conversion (docs/operations.md › Converter isolation): as the converter uid where the image allows it, in a
     * session of its own, with the runner's file, descriptor and process limits and the address space
     * {@see MERGE_ADDRESS_SPACE_BYTES}; argument array, no shell, stripped
     * environment (no git configuration or credential of the server is read), timeout. Without a runner (development)
     * git runs as an isolated process of the worker's uid. With isolation `sandbox`: in a sandbox of its own, the three
     * files read-only, the result on standard output. The raw standard output and the exit code (124 and above:
     * timeout, signal or a runner that could not start it).
     */
    protected function runMergeCommand(string $workingDirectory, ?DriveOfficeRenditionSettings $driveOfficeRenditionSettings = null): DriveCommandOutput
    {
        $driveCommandOutput = new DriveCommandOutput();
        $mergeSettings = $this->buildMergeSettings($driveOfficeRenditionSettings ?? DriveOfficeRenditionSettings::fromConfig());
        try {
            $driveConverterRun = $this->getDriveConverterIsolationService()->runConverter(
                $mergeSettings,
                $workingDirectory,
                self::GIT_BINARY,
                ['merge-file', '-p', '-L', 'mine', '-L', 'base', '-L', 'theirs', $workingDirectory . '/mine', $workingDirectory . '/base', $workingDirectory . '/theirs'],
                static::MERGE_TIMEOUT_SECONDS,
                true,
                false,
                DriveConverterSandboxRequest::create(static::MERGE_SANDBOX_SCRATCH_BYTES, static::MAX_MERGE_OUTPUT_BYTES)
            );
            $driveCommandOutput->standardOutput = $driveConverterRun->standardOutput;
            $driveCommandOutput->exitCode = $driveConverterRun->exitCode ?? 255;
        } catch (Throwable) {
            $driveCommandOutput->exitCode = 255;
        }
        return $driveCommandOutput;
    }

    /**
     * The converter settings of a merge: the address space {@see MERGE_ADDRESS_SPACE_BYTES} at every isolation level;
     * in the sandbox also {@see MERGE_SANDBOX_MAX_PROCESSES} (the runner's process limit counts every process of the
     * converter uid on the node, so it stays the setting there).
     */
    public function buildMergeSettings(DriveOfficeRenditionSettings $driveOfficeRenditionSettings): DriveOfficeRenditionSettings
    {
        $mergeSettings = clone $driveOfficeRenditionSettings;
        $mergeSettings->addressSpaceBytes = static::MERGE_ADDRESS_SPACE_BYTES;
        if ($mergeSettings->isolation === DriveOfficeRenditionSettings::ISOLATION_SANDBOX) {
            $mergeSettings->maxProcesses = min($mergeSettings->maxProcesses, static::MERGE_SANDBOX_MAX_PROCESSES);
        }
        return $mergeSettings;
    }

    protected function getDriveTenantContextService(): DriveTenantContextService
    {
        return DriveTenantContextService::instance();
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }

    public function isMergeableText(string $text): bool
    {
        return strlen($text) <= self::MAX_MERGE_BYTES && !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }
}

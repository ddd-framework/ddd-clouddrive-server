<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Merges\DriveCommandOutput;
use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Infrastructure\Services\Service;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use Throwable;

/**
 * Three-way text merge with `git merge-file` (base, mine, theirs): non-overlapping changes merge, overlapping ones are
 * a conflict and nothing is merged. Binary content (a NUL byte, invalid UTF-8) and files above the size limit are
 * never merged. The runner merges in the sandbox the same way; this service serves merges on the server and tests.
 */
class DriveTextMergeService extends Service
{
    public const int MAX_MERGE_BYTES = 2 * 1024 * 1024;

    public const string GIT_BINARY = 'git';

    /** @var int Seconds one merge may take */
    public const int MERGE_TIMEOUT_SECONDS = 30;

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
        if (DriveTenantContextService::instance()->isMultiTenantMode()) {
            // multi-tenant: the merge tool runs only in a per-job sandbox (plan §3.3.15), not wired in this release
            $driveTextMergeResult->outcome = DriveTextMergeResult::OUTCOME_NOT_MERGEABLE;
            return $driveTextMergeResult;
        }
        $temporaryDirectory = IsolatedProcess::createWorkingDirectory('drive-merge');
        try {
            file_put_contents($temporaryDirectory . '/mine', $mineText);
            file_put_contents($temporaryDirectory . '/base', $baseText);
            file_put_contents($temporaryDirectory . '/theirs', $theirsText);
            $driveCommandOutput = $this->runMergeCommand($temporaryDirectory);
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
        } finally {
            IsolatedProcess::removeWorkingDirectory($temporaryDirectory);
        }
    }

    /**
     * `git merge-file -p` on the three files of the working directory, through the converter runner like an Office
     * conversion (docs/operations.md › Converter isolation): as the converter uid where the image allows it, in a
     * session of its own, with the runner's file, descriptor and process limits; argument array, no shell, stripped
     * environment (no git configuration or credential of the server is read), timeout. Without a runner (development)
     * git runs as an isolated process of the worker's uid. The raw standard output and the exit code (124 and above:
     * timeout, signal or a runner that could not start it).
     */
    protected function runMergeCommand(string $workingDirectory): DriveCommandOutput
    {
        $driveCommandOutput = new DriveCommandOutput();
        try {
            /** @var DriveConverterIsolationService $driveConverterIsolationService */
            $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
            $driveConverterRun = $driveConverterIsolationService->runConverter(
                DriveOfficeRenditionSettings::fromConfig(),
                $workingDirectory,
                self::GIT_BINARY,
                ['merge-file', '-p', '-L', 'mine', '-L', 'base', '-L', 'theirs', $workingDirectory . '/mine', $workingDirectory . '/base', $workingDirectory . '/theirs'],
                static::MERGE_TIMEOUT_SECONDS,
                false,
                false
            );
            $driveCommandOutput->standardOutput = $driveConverterRun->standardOutput;
            $driveCommandOutput->exitCode = $driveConverterRun->exitCode ?? 255;
        } catch (Throwable) {
            $driveCommandOutput->exitCode = 255;
        }
        return $driveCommandOutput;
    }

    public function isMergeableText(string $text): bool
    {
        return strlen($text) <= self::MAX_MERGE_BYTES && !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }
}

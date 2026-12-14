<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveCollectionInspector;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The content index of the tenant: switched on, the search service and the embedder answering, the collection
 * provisioned, the tasks by state and the age of the oldest, and what the maintenance's self-healing still owes
 * (docs/operations.md › Content index › Self-healing): points without a meaning vector (counted now), FAILED tasks by
 * reason code (awaiting a retry or final), when the sweep last ran and last went through every file. `--format=json`
 * for scripts. Exit 1 when the index is on but the search service or the collection is missing; `collectionHint` then
 * says what to do (a missing collection: the next `app:drive:maintain` provisions it; to start at once
 * `app:drive:index:provision`, then `app:drive:index:reconcile`), also for a collection whose dense vectors have another
 * size than the settings (`collectionDimensions`).
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Shows the state of the tenant\'s content index')]
class DriveIndexStatus extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:status';

    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        $driveContentIndexSettings = $driveContentIndexService->getSettings();
        $isActive = $driveContentIndexSettings->isActive();
        $driveContentIndex = $isActive ? $driveContentIndexService->createContentIndex($driveContentIndexSettings) : null;
        $isEngineAvailable = $driveContentIndex !== null && $driveContentIndex->isAvailable();
        $isEngineAnswering = false;
        $collectionDenseDimensions = null;
        if ($driveContentIndex instanceof DriveCollectionInspector) {
            try {
                $collectionDenseDimensions = $driveContentIndex->findCollectionDenseDimensions();
                $isEngineAnswering = true;
            } catch (DriveContentIndexUnavailableException) {
                $isEngineAnswering = false;
            }
        }
        $isEmbedderConfigured = $driveContentIndexService->createTextEmbedder($driveContentIndexSettings) !== null;
        $driveIndexTaskCounts = $driveIndexTasksService->countTasks();
        $status = [
            'enabled' => $isActive,
            'engine' => $driveContentIndexSettings->engine,
            'collectionAvailable' => $isEngineAvailable,
            'collectionDimensions' => $collectionDenseDimensions,
            'collectionHint' => $driveContentIndex !== null ? $this->buildCollectionHint($driveContentIndex, $driveContentIndexSettings, $isEngineAvailable, $isEngineAnswering, $collectionDenseDimensions) : null,
            'embedderConfigured' => $isEmbedderConfigured,
            'embeddingProfile' => $driveContentIndexSettings->getEmbeddingProfileKey(),
            'taskTablePresent' => $driveIndexTaskCounts->isTablePresent,
            'pendingTasks' => $driveIndexTaskCounts->pendingCount,
            'runningTasks' => $driveIndexTaskCounts->runningCount,
            'failedTasks' => $driveIndexTaskCounts->failedCount,
            'oldestTaskAgeSeconds' => $driveIndexTaskCounts->oldestAgeSeconds,
            'pendingChangeTasks' => $driveIndexTaskCounts->pendingChangeCount,
            'oldestChangeTaskAgeSeconds' => $driveIndexTaskCounts->oldestChangeAgeSeconds,
            'pendingContentTasks' => $driveIndexTaskCounts->pendingContentCount,
        ];
        $pointsWithoutVector = null;
        if ($isEngineAvailable) {
            try {
                $pointsWithoutVector = $driveContentIndexService->createContentIndex($driveContentIndexSettings)->countPointsWithoutDenseVector();
            } catch (DriveContentIndexUnavailableException) {
                $pointsWithoutVector = null;
            }
        }
        $driveIndexTaskFailureCounts = $driveIndexTaskCounts->getFailureCounts();
        $failedTasksByReason = [];
        foreach ($driveIndexTaskFailureCounts->getElements() as $driveIndexTaskFailureCount) {
            $failedTasksByReason[$driveIndexTaskFailureCount->reasonCode] = $driveIndexTaskFailureCount->taskCount;
        }
        /** @var DriveIndexHealingService $driveIndexHealingService */
        $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
        $driveIndexHealingState = $isActive ? $driveIndexHealingService->findHealingState() : null;
        $formatTime = static fn(?int $timestamp): ?string => $timestamp !== null ? gmdate('Y-m-d\\TH:i:s\\Z', $timestamp) : null;
        $status += [
            // passages left without a vector on purpose (isDenseSkipped) are not counted
            'pointsWithoutVector' => $pointsWithoutVector,
            'failedTasksAwaitingRetry' => $driveIndexTaskFailureCounts->countAwaitingRetry(),
            'failedTasksFinal' => $driveIndexTaskFailureCounts->countFinal(),
            'failedTasksByReason' => $failedTasksByReason,
            'healLastSweepAt' => $formatTime($driveIndexHealingState?->lastSweepAt),
            'healLastSweepPassCompletedAt' => $formatTime($driveIndexHealingState?->lastSweepPassCompletedAt),
            'healSweepAfterNodeId' => $driveIndexHealingState?->sweepAfterNodeId,
            'healPassQueuedFiles' => $driveIndexHealingState?->passQueuedFileCount,
            'healPassRequestedTexts' => $driveIndexHealingState?->passRequestedTextCount,
            'healPassFinalTexts' => $driveIndexHealingState?->passFinalTextCount,
            // a stop of the maintenance's self-healing (the search service not reachable from it) and its runs in a row
            'healLastStoppedReason' => $driveIndexHealingState?->lastStoppedReason,
            'healLastStoppedAt' => $formatTime($driveIndexHealingState?->lastStoppedAt),
            'healStoppedRuns' => $driveIndexHealingState?->stoppedRunCount,
        ];
        if ($input->getOption('format') === 'json') {
            $output->writeln((string)json_encode($status, JSON_PRETTY_PRINT));
        } else {
            $symfonyStyle = new SymfonyStyle($input, $output);
            $rows = [];
            foreach ($status as $name => $value) {
                if (is_array($value)) {
                    $value = implode(', ', array_map(static fn(string|int $key, mixed $count): string => $key . ' ' . $count, array_keys($value), $value)) ?: '-';
                }
                $rows[] = [$name, is_bool($value) ? ($value ? 'yes' : 'no') : ($value === null ? '-' : (string)$value)];
            }
            $symfonyStyle->table(['', 'value'], $rows);
        }
        return $isActive && !$isEngineAvailable ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * What an operator does about the collection: null when it answers with the settings' dimensions. A missing one is
     * provisioned by the next `app:drive:maintain` (or at once by `app:drive:index:provision`, then
     * `app:drive:index:reconcile`); a search service that is not configured or does not answer is named first.
     */
    protected function buildCollectionHint(DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings, bool $isCollectionAvailable, bool $isEngineAnswering, ?int $collectionDenseDimensions): ?string
    {
        if (!$driveContentIndex instanceof DriveCollectionInspector) {
            return $isCollectionAvailable ? null : sprintf(
                'no search service in this pod (%s unset or contentIndex.engine not qdrant): set it here and on the maintenance pod; the next app:drive:maintain then provisions a missing collection',
                DriveContentIndexSettings::QDRANT_URL_ENV_NAME
            );
        }
        if (!$isEngineAnswering) {
            return sprintf(
                'the search service does not answer this pod (%s, its key, a NetworkPolicy): once it answers, the next app:drive:maintain provisions a missing collection',
                DriveContentIndexSettings::QDRANT_URL_ENV_NAME
            );
        }
        if ($collectionDenseDimensions === null) {
            return 'the collection is missing: the next app:drive:maintain provisions it and queues every file; to start at once run app:drive:index:provision, then app:drive:index:reconcile';
        }
        return DriveIndexHealingService::buildCollectionDimensionsProblem($collectionDenseDimensions, $driveContentIndexSettings->dimensions);
    }
}

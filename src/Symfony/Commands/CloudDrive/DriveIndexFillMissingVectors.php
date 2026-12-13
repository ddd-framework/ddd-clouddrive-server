<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Counts the tenant's index points without a dense vector (meaning) — FACTS and CONTENT apart — and writes an index
 * task for every file that has one (at most `--limit` files per run), so its points get their vectors: after an
 * embedder was added to a tenant that indexed words only, or an embedder outage. `--dryRun` counts only. The jobs run
 * on `drive_index`; Qdrant 1.13 or later. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Counts index points without a meaning vector and queues their files for indexing')]
class DriveIndexFillMissingVectors extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:fill-missing-vectors';

    /** Files one run queues at most (unless `--limit`) */
    public const int DEFAULT_LIMIT = 10000;

    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count only, queue nothing');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Files queued at most', (string)self::DEFAULT_LIMIT);
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        $driveContentIndexSettings = $driveContentIndexService->getSettings();
        if (!$driveContentIndexSettings->isActive()) {
            $symfonyStyle->warning('The content index is off for this tenant: nothing to count.');
            return Command::SUCCESS;
        }
        $driveTextEmbedder = $driveContentIndexService->createTextEmbedder($driveContentIndexSettings);
        $canEmbedDocuments = $driveTextEmbedder !== null && !$driveTextEmbedder->isLeavingCluster();
        $driveContentIndex = $driveContentIndexService->createContentIndex($driveContentIndexSettings);
        $isDryRun = (bool)$input->getOption('dryRun');
        $counts = [
            'factsPointsWithoutVector' => $driveContentIndex->countPointsWithoutDenseVector(DriveIndexPointPayload::KIND_FACTS),
            'contentPointsWithoutVector' => $driveContentIndex->countPointsWithoutDenseVector(DriveIndexPointPayload::KIND_CONTENT),
            'documentEmbedderConfigured' => $canEmbedDocuments,
            'queuedFiles' => 0,
            'dryRun' => $isDryRun,
        ];
        if (!$isDryRun && $canEmbedDocuments && ($counts['factsPointsWithoutVector'] + $counts['contentPointsWithoutVector']) > 0) {
            /** @var DriveIndexTasksService $driveIndexTasksService */
            $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
            $limit = max(1, (int)$input->getOption('limit'));
            foreach ($driveContentIndex->findSpaceIdsOfNodesWithoutDenseVector($limit) as $driveNodeId => $driveSpaceId) {
                if ($driveSpaceId > 0 && $driveIndexTasksService->writeTask($driveSpaceId, (int)$driveNodeId, DriveIndexTask::SCOPE_NODE, DriveIndexTask::PRIORITY_BACKFILL)) {
                    $counts['queuedFiles']++;
                }
            }
        }
        if ($input->getOption('format') === 'json') {
            $output->writeln((string)json_encode($counts, JSON_PRETTY_PRINT));
        } else {
            $rows = [];
            foreach ($counts as $name => $value) {
                $rows[] = [$name, is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value];
            }
            $symfonyStyle->table(['', 'value'], $rows);
            if (!$canEmbedDocuments) {
                $symfonyStyle->note('No embedder for documents (none configured, or it leaves the cluster): points keep no vector, nothing is queued.');
            }
        }
        return Command::SUCCESS;
    }
}

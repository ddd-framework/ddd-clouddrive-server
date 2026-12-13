<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Indexes the named nodes again ahead of every waiting task: a task of {@see DriveIndexTask::PRIORITY_OPERATOR} per
 * node (a folder: its files below, at the same priority), taken by the next `drive_index` job (with
 * `contentIndex.freshFirst`). `--now` runs them in this process instead — the named nodes (their PENDING task whatever
 * its attempts and back-off), the files below a named folder and the passage vectors they owe — until done or
 * `--maxSeconds`; the rest stays queued. To check a captioned
 * or OCR'd folder at once while a backfill waits. Multi-tenant: `--tenant=<id>`.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Indexes the named files or folders again ahead of the waiting tasks; --now runs them in this process')]
class DriveIndexReindex extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:reindex';

    /** How long `--now` runs tasks unless `--maxSeconds` */
    public const int DEFAULT_MAX_SECONDS = 600;

    /** Nodes one run names at most */
    public const int MAX_NODES = 1000;

    protected function configure(): void
    {
        $this->addOption('nodes', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Node ids (files or folders), several or comma separated');
        $this->addOption('now', null, InputOption::VALUE_NONE, 'Run the tasks in this process instead of waiting for drive_index');
        $this->addOption('maxSeconds', null, InputOption::VALUE_REQUIRED, 'How long --now runs tasks', (string)self::DEFAULT_MAX_SECONDS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $driveNodeIds = array_slice(array_map('intval', DriveDerivativesRetryFailed::splitOptionValues((array)$input->getOption('nodes'))), 0, self::MAX_NODES);
        $driveNodeIds = array_values(array_filter($driveNodeIds, static fn(int $driveNodeId): bool => $driveNodeId > 0));
        if ($driveNodeIds === []) {
            $symfonyStyle->error('Name the nodes: --nodes=<id>[,<id>…]');
            return Command::FAILURE;
        }
        $maxSeconds = max(1, (int)$input->getOption('maxSeconds'));
        set_time_limit($maxSeconds + 120);
        $driveContentIndexService = $this->getDriveContentIndexService();
        if (!$driveContentIndexService->getSettings()->isActive()) {
            $symfonyStyle->warning('The content index is off for this tenant: nothing to index.');
            return Command::SUCCESS;
        }
        $driveIndexTasksService = $this->getDriveIndexTasksService();
        $spaceIdsByNodeId = [];
        foreach (EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "id", "driveSpaceId" FROM "' . DBDriveNodeModel::getTableName() . '" WHERE "id" IN (' . implode(', ', array_fill(0, count($driveNodeIds), '?')) . ')',
            $driveNodeIds
        ) as $row) {
            $spaceIdsByNodeId[(int)$row['id']] = (int)$row['driveSpaceId'];
        }
        $queuedNodeIds = [];
        foreach ($driveNodeIds as $driveNodeId) {
            if (isset($spaceIdsByNodeId[$driveNodeId]) && $driveIndexTasksService->writeTask($spaceIdsByNodeId[$driveNodeId], $driveNodeId, DriveIndexTask::SCOPE_NODE, DriveIndexTask::PRIORITY_OPERATOR)) {
                $queuedNodeIds[] = $driveNodeId;
            }
        }
        $unknownNodeIds = array_values(array_diff($driveNodeIds, array_keys($spaceIdsByNodeId)));
        if ($unknownNodeIds !== []) {
            $symfonyStyle->warning('No such node: ' . implode(', ', $unknownNodeIds));
        }
        if (!(bool)$input->getOption('now')) {
            $symfonyStyle->success(sprintf('%d nodes queued ahead of the waiting tasks: %s', count($queuedNodeIds), implode(', ', $queuedNodeIds)));
            return Command::SUCCESS;
        }
        $startedAt = microtime(true);
        $ranTaskCount = 0;
        // the named nodes' tasks run once whatever their attempts and back-off; a task that ran here runs again only when
        // it is due (the next slice of a large file), never after a failed attempt or a back-off of this run
        $ranTaskIds = [];
        $minPriority = DriveIndexTask::PRIORITY_OPERATOR - DriveIndexTask::CONTENT_PRIORITY_OFFSET;
        try {
            // the named nodes, the files below a named folder, the passage vectors they owe (CONTENT below PRIORITY_OPERATOR)
            while (microtime(true) - $startedAt < $maxSeconds) {
                $dueTaskIds = array_flip($driveIndexTasksService->findPendingTaskIds($queuedNodeIds, $minPriority, 50));
                $taskIdsToRun = array_values(array_filter(
                    $driveIndexTasksService->findPendingTaskIds($queuedNodeIds, $minPriority, 50, true),
                    static fn(int $driveIndexTaskId): bool => !isset($ranTaskIds[$driveIndexTaskId]) || isset($dueTaskIds[$driveIndexTaskId])
                ));
                if ($taskIdsToRun === []) {
                    break;
                }
                foreach ($taskIdsToRun as $driveIndexTaskId) {
                    $driveContentIndexService->runTaskById($driveIndexTaskId, true);
                    $ranTaskIds[$driveIndexTaskId] = true;
                    $ranTaskCount++;
                    if (microtime(true) - $startedAt >= $maxSeconds) {
                        break;
                    }
                }
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error(sprintf('After %d tasks: %s', $ranTaskCount, $throwable->getMessage()));
            return Command::FAILURE;
        }
        $leftTaskIds = $driveIndexTasksService->findPendingTaskIds($queuedNodeIds, $minPriority, 1000, true);
        $symfonyStyle->success(sprintf(
            '%d tasks run in %d s for %d nodes%s',
            $ranTaskCount,
            (int)round(microtime(true) - $startedAt),
            count($queuedNodeIds),
            $leftTaskIds === [] ? '; nothing left.' : sprintf('; %d tasks left queued ahead of the others (--maxSeconds, or a failed attempt waiting for its back-off).', count($leftTaskIds))
        ));
        return Command::SUCCESS;
    }

    protected function getDriveContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }

    protected function getDriveIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }
}

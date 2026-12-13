<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Compacts the tenant's `drive_index` queue ({@see DriveIndexTasksService::compactIndexQueue()}; `app:drive:maintain`
 * does it every run): undelivered jobs whose task is gone or not PENDING deleted, one job kept per PENDING task.
 * `--dryRun` counts only; at most `--limit` deletions. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Deletes index jobs of tasks gone or not PENDING and duplicate jobs, one kept per waiting task')]
class DriveIndexCompactQueue extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:compact-queue';

    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count only, delete nothing');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Jobs deleted at most', (string)DriveIndexTasksService::QUEUE_COMPACTION_DEFAULT_LIMIT);
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        $driveIndexQueueCompaction = $driveIndexTasksService->compactIndexQueue((bool)$input->getOption('dryRun'), max(1, (int)$input->getOption('limit')));
        $counts = [
            'checkedJobs' => $driveIndexQueueCompaction->checkedJobCount,
            'deletedJobsOfMissingTask' => $driveIndexQueueCompaction->deletedJobsOfMissingTaskCount,
            'deletedJobsOfTaskNotPending' => $driveIndexQueueCompaction->deletedJobsOfTaskNotPendingCount,
            'deletedDuplicateJobs' => $driveIndexQueueCompaction->deletedDuplicateJobCount,
            'keptJobs' => $driveIndexQueueCompaction->keptJobCount,
            'unreadableJobs' => $driveIndexQueueCompaction->unreadableJobCount,
            'limitReached' => $driveIndexQueueCompaction->isLimitReached,
            'dryRun' => $driveIndexQueueCompaction->isDryRun,
        ];
        if ($input->getOption('format') === 'json') {
            $output->writeln((string)json_encode($counts, JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }
        $rows = [];
        foreach ($counts as $name => $value) {
            $rows[] = [$name, is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value];
        }
        (new SymfonyStyle($input, $output))->table(['', 'value'], $rows);
        return Command::SUCCESS;
    }
}

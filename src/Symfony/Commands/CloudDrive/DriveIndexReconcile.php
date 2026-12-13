<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes an index task for every file of the tenant's spaces (or of `--spaceId`) and dispatches the tasks that stayed
 * PENDING or FAILED: the first fill after provisioning, a rebuild after a profile change, the weekly safety net. The
 * jobs run on `drive_index`; what the index lacks is filled in, what it holds too much is deleted.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Writes a content index task for every file of the tenant (or of one space)')]
class DriveIndexReconcile extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:reconcile';

    protected function configure(): void
    {
        $this->addOption('spaceId', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these spaces');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        if (!$driveContentIndexService->getSettings()->isActive()) {
            $symfonyStyle->warning('The content index is off for this tenant: nothing to reconcile.');
            return Command::SUCCESS;
        }
        $driveSpaceIds = array_values(array_filter(array_map('intval', (array)$input->getOption('spaceId')), static fn (int $driveSpaceId): bool => $driveSpaceId > 0));
        $fileCount = $driveContentIndexService->reconcile($driveSpaceIds);
        $symfonyStyle->success(sprintf('%d files queued for the content index.', $fileCount));
        return Command::SUCCESS;
    }
}

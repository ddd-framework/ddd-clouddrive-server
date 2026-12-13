<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Drops the tenant's collection of the content index (a retired tenant, or before a rebuild from scratch). Needs
 * `--confirm`; the search answers by name until the collection is provisioned and filled again.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Drops the tenant\'s collection of the content index (--confirm)')]
class DriveIndexDrop extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:drop';

    protected function configure(): void
    {
        $this->addOption('confirm', null, InputOption::VALUE_NONE, 'Really drop the collection');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        if (!$input->getOption('confirm')) {
            $symfonyStyle->error('Pass --confirm to drop the tenant\'s collection.');
            return Command::FAILURE;
        }
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        try {
            $driveContentIndexService->dropTenant();
        } catch (DriveContentIndexUnavailableException $exception) {
            $symfonyStyle->error($exception->reasonCode . ': ' . $exception->getMessage());
            return Command::FAILURE;
        }
        $symfonyStyle->success('Collection dropped.');
        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * After the drive database was restored in place (same cluster, an older state): starts a new restore generation, so
 * every host's feed cursor from before is refused with 409 `CURSOR_FROM_OTHER_EPOCH` and the host starts its feed over
 * (docs/api.md 3.4, docs/operations.md › Restore). Without `--reason` it only prints the current epoch.
 */
#[AsCommand(name: 'app:drive:feed:new-epoch', description: 'Starts a new epoch of the change feed after a restore of the drive database (prints the current one without --reason)')]
class DriveFeedNewEpoch extends Command
{
    protected function configure(): void
    {
        $this->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why: e.g. "restored to 2026-12-01 10:00 UTC"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveRestoreGenerationsService $driveRestoreGenerationsService */
        $driveRestoreGenerationsService = DDDService::instance()->getService(DriveRestoreGenerationsService::class);
        $reason = trim((string)$input->getOption('reason'));
        if ($reason === '') {
            $symfonyStyle->text('Current epoch: ' . $driveRestoreGenerationsService->getCurrentEpoch() . ' (pass --reason to start a new one)');
            return Command::SUCCESS;
        }
        $driveRestoreGeneration = $driveRestoreGenerationsService->startNewRestoreGeneration($reason);
        $symfonyStyle->success(sprintf('Restore generation %d started; epoch %s.', (int)$driveRestoreGeneration->restoreGeneration, $driveRestoreGenerationsService->getCurrentEpoch()));
        return Command::SUCCESS;
    }
}

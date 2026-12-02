<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveReconcileService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * After a restore of the database or the bucket: lists the blobs whose object is missing in the store (with their
 * versions and nodes); `--apply` marks them FAILED (`STORE_OBJECT_MISSING`). Runs as SYSTEM.
 */
#[AsCommand(name: 'app:drive:reconcile', description: 'Checks every blob against the store after a restore (report; --apply marks the missing ones)')]
class DriveReconcile extends Command
{
    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Mark blobs without their object FAILED (STORE_OBJECT_MISSING)');
        $this->addOption('maxBlobs', null, InputOption::VALUE_REQUIRED, 'Stop after this many blobs', '100000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        foreach ($driveReconcileService->reconcileBlobObjects((bool)$input->getOption('apply'), max(1, (int)$input->getOption('maxBlobs'))) as $resultLine) {
            $symfonyStyle->text($resultLine);
        }
        return Command::SUCCESS;
    }
}

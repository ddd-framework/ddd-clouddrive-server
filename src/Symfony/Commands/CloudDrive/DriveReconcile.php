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
 * versions and nodes); `--verifyContent` also reads every present object and compares size and sha256; `--apply` marks
 * them FAILED (`STORE_OBJECT_MISSING`, `CONTENT_MISMATCH`). Runs as SYSTEM. Exit 1 when a blob is missing or differs.
 * A progress line every 100 blobs and every 30 s (checked of total, findings so far, with `--verifyContent` bytes read
 * and rate); the findings and the summary follow at the end.
 */
#[AsCommand(name: 'app:drive:reconcile', description: 'Checks every blob against the store after a restore (report; --apply marks the missing ones)')]
class DriveReconcile extends Command
{
    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Mark blobs without their object FAILED (STORE_OBJECT_MISSING)');
        $this->addOption('verifyContent', null, InputOption::VALUE_NONE, 'Read every present object and compare its size and sha256 with the blob (after an import of objects)');
        $this->addOption('maxBlobs', null, InputOption::VALUE_REQUIRED, 'Stop after this many blobs', '100000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveReconcileService $driveReconcileService */
        $driveReconcileService = DDDService::instance()->getService(DriveReconcileService::class);
        $resultLines = $driveReconcileService->reconcileBlobObjects((bool)$input->getOption('apply'), max(1, (int)$input->getOption('maxBlobs')), (bool)$input->getOption('verifyContent'), $output);
        foreach ($resultLines as $resultLine) {
            $symfonyStyle->text($resultLine);
        }
        // one line per blob found wrong, then the summary
        return count($resultLines) > 1 ? Command::FAILURE : Command::SUCCESS;
    }
}

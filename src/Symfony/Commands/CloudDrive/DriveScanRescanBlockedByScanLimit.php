<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * After the scan limit was raised (clamd.conf and the settings): the files locked for their size go back to the scan at
 * once, and every failed scan is dispatched again. `app:drive:maintain` does the same in every round; this command does
 * not wait for it. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Puts files locked above the malware scan limit back to the scan once the limit allows them, and dispatches failed scans again'
)]
class DriveScanRescanBlockedByScanLimit extends Command
{
    public const string COMMAND_NAME = 'app:drive:scan:rescan-blocked-by-scan-limit';

    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'List what would be put back, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(3600);
        // a command of the service runs as SYSTEM (DriveCallContextService's default without a verified context)
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        try {
            /** @var DriveMaintenanceService $driveMaintenanceService */
            $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
            $resultLines = $driveMaintenanceService->rescanBlobsBlockedByScanLimitNow($isDryRun);
            foreach ($resultLines as $resultLine) {
                $symfonyStyle->text($resultLine);
            }
            $symfonyStyle->success(sprintf('%d actions%s.', count($resultLines), $isDryRun ? ' (dry run)' : ''));
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
    }
}

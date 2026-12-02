<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveStoreProbeService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Checks the configured drive bucket for the guarantees the service builds on (docs/operations.md › Store probe):
 * conditional PUT, copy and multipart completion, HEAD, ranged GET, delete, versioning with expiring old versions, no
 * object lock. Writes only below `_probe/<random>/` (inside the store's prefix) and removes it again. Exit code 1 when
 * a required guarantee is missing.
 */
#[AsCommand(name: 'app:drive:store-probe', description: 'Checks the drive bucket for the guarantees the service needs (pass/fail/unsupported; exit 1 when one is missing)')]
class DriveStoreProbe extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveStoreProbeService $driveStoreProbeService */
        $driveStoreProbeService = DDDService::instance()->getService(DriveStoreProbeService::class);
        $driveStoreProbeResults = $driveStoreProbeService->probeConfiguredStore();
        $rows = [];
        foreach ($driveStoreProbeResults->getElements() as $driveStoreProbeResult) {
            $rows[] = [$driveStoreProbeResult->check, $driveStoreProbeResult->outcome, $driveStoreProbeResult->isRequired ? 'yes' : 'no', $driveStoreProbeResult->detail];
        }
        $symfonyStyle->table(['Check', 'Result', 'Required', 'Seen'], $rows);
        if ($driveStoreProbeResults->hasMissingGuarantee()) {
            $symfonyStyle->error('A guarantee the drive service builds on is missing (a required row is not "pass").');
            return Command::FAILURE;
        }
        $symfonyStyle->success('The store gives every guarantee the drive service builds on.');
        return Command::SUCCESS;
    }
}

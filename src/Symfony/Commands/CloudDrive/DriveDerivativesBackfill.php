<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Released files without their previews get them requested now, at low priority, instead of `backfill.ratePerMinute`
 * blobs per maintenance run ({@see DriveBlobDerivativesService::backfillDerivatives()}): pictures, PDFs, text files
 * (their excerpt) and, where Office renditions are on, Office documents (last, their jobs delayed behind the others).
 * `--family` limits the source families (PICTURE, PDF, TEXT, OFFICE), `--limit` the blobs (default 1000), `--dryRun`
 * counts and lists, changes nothing. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Requests the previews of released files that have none yet (pictures, PDFs, text excerpts, Office documents where renditions are on)'
)]
class DriveDerivativesBackfill extends Command
{
    public const string COMMAND_NAME = 'app:drive:derivatives:backfill';

    public const int DEFAULT_LIMIT = 1000;

    protected function configure(): void
    {
        $this
            ->addOption('family', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Source families, several or comma separated: ' . implode(', ', DriveBlobDerivativesService::SOURCE_FAMILIES) . ' (default: all)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'The most blobs requested in this run', (string)self::DEFAULT_LIMIT)
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count and list the blobs that would be requested, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(1800);
        // a command of the service runs as SYSTEM (DriveCallContextService's default without a verified context)
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $sourceFamilies = DriveDerivativesRetryFailed::splitOptionValues((array)$input->getOption('family'));
        $sourceFamilies = $sourceFamilies !== [] ? $sourceFamilies : DriveBlobDerivativesService::SOURCE_FAMILIES;
        $limit = (int)$input->getOption('limit');
        if ($limit < 1) {
            $symfonyStyle->error('--limit is a positive number of blobs');
            return Command::INVALID;
        }
        try {
            $driveBlobDerivativesService = $this->getDriveBlobDerivativesService();
            if (!$driveBlobDerivativesService->isAvailable()) {
                $symfonyStyle->warning('Previews are off here or the table DriveBlobDerivatives is missing (app:drive:schema:apply): nothing to backfill.');
                return Command::SUCCESS;
            }
            $driveBlobDerivativesBackfill = $driveBlobDerivativesService->backfillDerivatives($sourceFamilies, $limit, $isDryRun);
            foreach (DriveBlobDerivativesService::SOURCE_FAMILIES as $sourceFamily) {
                if (in_array($sourceFamily, array_map('strtoupper', $sourceFamilies), true)) {
                    $symfonyStyle->text(sprintf('%s: %d blobs%s', $sourceFamily, $driveBlobDerivativesBackfill->countBlobsOfSourceFamily($sourceFamily), $isDryRun ? ' would be requested' : ' requested'));
                }
            }
            if ($driveBlobDerivativesBackfill->officeSkippedReason !== null) {
                $symfonyStyle->note('OFFICE skipped: ' . $driveBlobDerivativesBackfill->officeSkippedReason);
            }
            if ($driveBlobDerivativesBackfill->driveBlobIds !== []) {
                $symfonyStyle->text('Blobs: ' . implode(', ', $driveBlobDerivativesBackfill->driveBlobIds) . ($driveBlobDerivativesBackfill->countBlobs() > count($driveBlobDerivativesBackfill->driveBlobIds) ? ', …' : ''));
            }
            $symfonyStyle->success(sprintf(
                '%d blobs %s.',
                $driveBlobDerivativesBackfill->countBlobs(),
                $isDryRun ? 'would get their previews requested (dry run)' : 'got their previews requested: the drive_render consumers make them'
            ));
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
    }

    protected function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }
}

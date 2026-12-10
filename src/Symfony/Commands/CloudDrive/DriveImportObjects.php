<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveObjectImportService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Copies the objects of every blob from another store into the drive's store, each checked against the blob's size and
 * sha256 first (docs/operations.md › Import of a 0.9 drive). The source store is configured like the drive's: its
 * settings (driver, prefix, path style) in `Common.ObjectStorage`, its place and keys in
 * `PLATFORM_STORAGE_<NAME>_{URL,REGION,BUCKET,ACCESS_KEY_ID,SECRET_ACCESS_KEY}`. Idempotent; exit 1
 * when an object is missing in the source, differs or fails. A progress line every 100 blobs and every 30 s; `--dryRun`
 * reads no object (HEAD only); `--shard=i/n` splits the blobs for n processes side by side.
 */
#[AsCommand(name: 'app:drive:import-objects', description: 'Copies the blob objects from another store (e.g. the old bucket of a 0.9 host) into the drive\'s store, sha256-checked')]
class DriveImportObjects extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('sourceStore', null, InputOption::VALUE_REQUIRED, 'Name of the source store (Common.ObjectStorage, PLATFORM_STORAGE_<NAME>_*)')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'HEAD only: existence and size of every object in the source, nothing read or written (sha256 at the real run)')
            ->addOption('verifyExisting', null, InputOption::VALUE_NONE, 'Also read objects already in the drive\'s store and compare their sha256')
            ->addOption('maxBlobs', null, InputOption::VALUE_REQUIRED, 'Stop after this many blobs', '100000')
            ->addOption('shard', null, InputOption::VALUE_REQUIRED, 'Only this part of the blobs, <index>/<count> by blob id (0/4 … 3/4: four processes side by side)', '0/1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $sourceStoreName = trim((string)$input->getOption('sourceStore'));
        if ($sourceStoreName === '') {
            $symfonyStyle->error('--sourceStore is required.');
            return Command::INVALID;
        }
        if (preg_match('#^(\d+)/(\d+)$#', (string)$input->getOption('shard'), $shardMatch) !== 1 || (int)$shardMatch[2] < 1 || (int)$shardMatch[1] >= (int)$shardMatch[2]) {
            $symfonyStyle->error('--shard is <index>/<count> with 0 <= index < count, e.g. 0/4.');
            return Command::INVALID;
        }
        /** @var DriveObjectImportService $driveObjectImportService */
        $driveObjectImportService = DDDService::instance()->getService(DriveObjectImportService::class);
        try {
            $driveObjectImportReport = $driveObjectImportService->copyBlobObjectsFromStore(
                $sourceStoreName,
                (bool)$input->getOption('dryRun'),
                (bool)$input->getOption('verifyExisting'),
                max(1, (int)$input->getOption('maxBlobs')),
                $output,
                (int)$shardMatch[1],
                (int)$shardMatch[2]
            );
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
        foreach ($driveObjectImportReport->lines as $line) {
            $symfonyStyle->text($line);
        }
        return $driveObjectImportReport->hasProblems() ? Command::FAILURE : Command::SUCCESS;
    }
}

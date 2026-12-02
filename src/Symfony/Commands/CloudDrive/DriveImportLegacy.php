<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyImportReport;
use DDD\Domain\CloudDrive\Services\Server\DriveLegacyImportService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Imports the export of a host's embedded 0.9 drive into the service's empty database (docs/operations.md › Import of a
 * 0.9 drive): `--dryRun` writes and rolls back, `--verify` only compares. A second run with the same file finds the
 * export's marker and verifies instead of writing. Exit 0 when imported, dry-run clean, already imported or verified;
 * 1 when refused or a check fails (nothing written).
 */
#[AsCommand(name: 'app:drive:import-0.9', description: 'Imports a 0.9 drive export (rows and anchors of a host) into the empty drive database: --dryRun, --verify')]
class DriveImportLegacy extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'The export file (format ddd-clouddrive-0.9-export)')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Write everything in a transaction that is rolled back')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Write nothing: compare the service with the export (rows, anchors, sequences, marker)')
            ->addOption('expectSourceDatabase', null, InputOption::VALUE_REQUIRED, 'Refuse an export of another host database')
            ->addOption('wipeTarget', null, InputOption::VALUE_REQUIRED, 'Development only: empty the drive tables of this database (its name, as current_database()) in the same transaction first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveLegacyImportService $driveLegacyImportService */
        $driveLegacyImportService = DDDService::instance()->getService(DriveLegacyImportService::class);
        try {
            $driveLegacyExportBundle = $driveLegacyImportService->readBundleFile((string)$input->getArgument('file'));
            $symfonyStyle->text(sprintf(
                'export sha256 %s, from %s at %s, %d anchors',
                $driveLegacyExportBundle->sha256,
                $driveLegacyExportBundle->sourceDatabase ?? 'unknown database',
                $driveLegacyExportBundle->exportedAt ?? 'unknown time',
                $driveLegacyExportBundle->spaceAnchors->count()
            ));
            $expectedSourceDatabase = $input->getOption('expectSourceDatabase') !== null ? (string)$input->getOption('expectSourceDatabase') : null;
            if ($input->getOption('verify')) {
                $driveLegacyImportReport = $driveLegacyImportService->verifyBundle($driveLegacyExportBundle);
            } else {
                $wipeTargetDatabaseName = $input->getOption('wipeTarget') !== null ? (string)$input->getOption('wipeTarget') : null;
                $driveLegacyImportReport = $driveLegacyImportService->importBundle($driveLegacyExportBundle, (bool)$input->getOption('dryRun'), $wipeTargetDatabaseName, $expectedSourceDatabase);
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error('Nothing written: ' . $throwable->getMessage());
            return Command::FAILURE;
        }
        $this->renderReport($driveLegacyImportReport, $symfonyStyle, $output);
        return $driveLegacyImportReport->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }

    protected function renderReport(DriveLegacyImportReport $driveLegacyImportReport, SymfonyStyle $symfonyStyle, OutputInterface $output): void
    {
        if ($driveLegacyImportReport->tableCounts->count() > 0) {
            $table = new Table($output);
            $table->setHeaders(['table', 'exported', 'left out', 'imported (by id)', 'rows in the service']);
            foreach ($driveLegacyImportReport->tableCounts->getElements() as $driveLegacyImportTableCount) {
                $table->addRow([$driveLegacyImportTableCount->tableName, $driveLegacyImportTableCount->exportedRows, $driveLegacyImportTableCount->skippedRows, $driveLegacyImportTableCount->importedRows, $driveLegacyImportTableCount->targetRows]);
            }
            $table->render();
        }
        foreach ($driveLegacyImportReport->lines as $line) {
            $symfonyStyle->text($line);
        }
        if ($driveLegacyImportReport->epochBefore !== null) {
            $symfonyStyle->text('feed epoch before: ' . $driveLegacyImportReport->epochBefore . ($driveLegacyImportReport->epochAfter !== null ? ', after: ' . $driveLegacyImportReport->epochAfter : ''));
        }
        if ($driveLegacyImportReport->problems !== []) {
            $symfonyStyle->listing($driveLegacyImportReport->problems);
        }
        $message = $driveLegacyImportReport->outcome . ($driveLegacyImportReport->outcome === DriveLegacyImportReport::OUTCOME_REFUSED ? ': nothing written' : '');
        if ($driveLegacyImportReport->isSuccessful()) {
            $symfonyStyle->success($message);
            return;
        }
        $symfonyStyle->error($message);
    }
}

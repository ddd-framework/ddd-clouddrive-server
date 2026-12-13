<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Scanned PDFs stored before OCR (or while it was off or unavailable) get their text derived again, now with OCR
 * ({@see DriveDocumentTextService::backfillTexts()}): `--reason=NO_TEXT_LAYER` (default) or `--reason=EXTRACTION_FAILED`
 * (PDFs whose extraction failed, e.g. a sandbox that could not start), `--family=PDF` (the
 * only family), `--limit` (default 1000 PDFs), `--dryRun` counts and lists, changes nothing. The `drive_derive`
 * consumers read them (CPU: `contentIndex.ocr` caps each document). Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Derives the text of scanned PDFs again with OCR (PDFs stored without a text layer before OCR was on)'
)]
class DriveIndexTextBackfill extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:text-backfill';

    public const int DEFAULT_LIMIT = 1000;

    protected function configure(): void
    {
        $this
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Which PDFs: ' . DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER . ' (no text layer, OCR not read) or ' . DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED . ' (the extraction failed)', DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER)
            ->addOption('family', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Families: ' . implode(', ', DriveDocumentTextService::BACKFILL_FAMILIES) . ' (default: all)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'The most documents requested in this run', (string)self::DEFAULT_LIMIT)
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count and list the documents that would be read again, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(3600);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $families = DriveDerivativesRetryFailed::splitOptionValues((array)$input->getOption('family'));
        $limit = (int)$input->getOption('limit');
        if ($limit < 1) {
            $symfonyStyle->error('--limit is a positive number of documents');
            return Command::INVALID;
        }
        try {
            $driveDocumentTextBackfill = $this->getDriveDocumentTextService()->backfillTexts(
                (string)$input->getOption('reason'),
                $families !== [] ? $families : DriveDocumentTextService::BACKFILL_FAMILIES,
                $limit,
                $isDryRun
            );
            if ($driveDocumentTextBackfill->skippedReason !== null) {
                $symfonyStyle->warning('Nothing to backfill: ' . $driveDocumentTextBackfill->skippedReason . '.');
                return Command::SUCCESS;
            }
            $symfonyStyle->text(sprintf('%d released PDFs looked at', $driveDocumentTextBackfill->examinedBlobCount));
            if ($driveDocumentTextBackfill->driveBlobIds !== []) {
                $symfonyStyle->text('Blobs: ' . implode(', ', $driveDocumentTextBackfill->driveBlobIds) . ($driveDocumentTextBackfill->requestedBlobCount > count($driveDocumentTextBackfill->driveBlobIds) ? ', …' : ''));
            }
            $symfonyStyle->success(sprintf(
                '%d PDFs %s.',
                $driveDocumentTextBackfill->requestedBlobCount,
                $isDryRun ? 'would be read again (dry run)' : 'requested: the drive_derive consumers read them again, with OCR'
            ));
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
    }

    protected function getDriveDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }
}

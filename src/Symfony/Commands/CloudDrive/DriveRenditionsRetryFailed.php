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
 * Office documents whose PDF rendition failed before get converted again
 * ({@see DriveBlobDerivativesService::retryFailedOfficeRenditions()}): the failure marker next to the blob is deleted,
 * its FAILED `OFFICE_UNCONVERTIBLE` previews go back to PENDING and its derivative job is sent. For markers written by
 * an older or broken setup (a converter fixed since, a missing font). The blobs come from the FAILED
 * `OFFICE_UNCONVERTIBLE` rows, or `--blob`; `--reason` keeps those whose marker has one of the reason codes (CONVERSION,
 * TIMEOUT, TOO_LARGE, NOT_A_DOCUMENT, …); `--limit` caps the blobs of one run; `--dryRun` lists and changes nothing.
 * Multi-tenant: `--tenant=<id>` or `--all-tenants`.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Converts Office documents again whose PDF rendition failed before: deletes the failure marker, resets the FAILED OFFICE_UNCONVERTIBLE previews and sends the job'
)]
class DriveRenditionsRetryFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:renditions:retry-failed';

    /** The most blob ids the command lists per reason */
    public const int MAX_LISTED_BLOB_IDS = 200;

    /** The reason shown for a blob without a failure marker */
    public const string NO_MARKER = 'NO_MARKER';

    protected function configure(): void
    {
        $this
            ->addOption('reason', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only blobs whose failure marker has one of these reason codes, several or comma separated (e.g. CONVERSION,TIMEOUT); default: every blob')
            ->addOption('blob', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these blob ids, several or comma separated (default: the blobs with FAILED OFFICE_UNCONVERTIBLE previews)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'The most blobs of this run', (string)DriveBlobDerivativesService::DEFAULT_RENDITION_RETRY_LIMIT)
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'List the blobs that would be converted again, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(600);
        // a command of the service runs as SYSTEM (DriveCallContextService's default without a verified context)
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $markerReasonCodes = DriveDerivativesRetryFailed::splitOptionValues((array)$input->getOption('reason'));
        $driveBlobIds = array_map('intval', DriveDerivativesRetryFailed::splitOptionValues((array)$input->getOption('blob')));
        $limit = (int)$input->getOption('limit');
        if ($limit < 1) {
            $symfonyStyle->error('--limit must be 1 or more.');
            return Command::FAILURE;
        }
        try {
            $driveOfficeRenditionRetries = $this->getDriveBlobDerivativesService()->retryFailedOfficeRenditions($markerReasonCodes, $driveBlobIds, $limit, $isDryRun);
            $blobIdsByReason = [];
            $resetDerivativeCount = 0;
            $deletedMarkerCount = 0;
            $requestedJobCount = 0;
            foreach ($driveOfficeRenditionRetries->getElements() as $driveOfficeRenditionRetry) {
                $blobIdsByReason[$driveOfficeRenditionRetry->markerReasonCode ?? self::NO_MARKER][] = $driveOfficeRenditionRetry->driveBlobId;
                $resetDerivativeCount += $driveOfficeRenditionRetry->resetDerivativeCount;
                $deletedMarkerCount += $driveOfficeRenditionRetry->isMarkerDeleted ? 1 : 0;
                $requestedJobCount += $driveOfficeRenditionRetry->isJobRequested ? 1 : 0;
            }
            foreach ($blobIdsByReason as $markerReasonCode => $blobIds) {
                $listedBlobIds = array_slice($blobIds, 0, self::MAX_LISTED_BLOB_IDS);
                $symfonyStyle->text(sprintf(
                    '%s: %d blobs%s: %s%s',
                    $markerReasonCode,
                    count($blobIds),
                    $isDryRun ? ' would be converted again' : ' converted again',
                    implode(', ', $listedBlobIds),
                    count($blobIds) > count($listedBlobIds) ? ', …' : ''
                ));
            }
            $symfonyStyle->success($isDryRun
                ? sprintf('%d blobs, %d previews would go back to PENDING (dry run).', $driveOfficeRenditionRetries->count(), $resetDerivativeCount)
                : sprintf('%d blobs: %d failure markers deleted, %d previews back to PENDING, %d jobs sent.', $driveOfficeRenditionRetries->count(), $deletedMarkerCount, $resetDerivativeCount, $requestedJobCount));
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

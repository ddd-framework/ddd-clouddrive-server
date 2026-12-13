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
 * FAILED previews of the given failure reason codes (`--reason`, several, also codes set by hand) go back to PENDING
 * and the next `app:drive:maintain` sends their jobs ({@see DriveBlobDerivativesService::retryFailedDerivatives()}):
 * after a fix (more CPU, a release with a better decode, a higher pixel cap). `--blob` limits it to blobs, `--dryRun`
 * lists the blobs and changes nothing. Multi-tenant: `--tenant=<id>`.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Puts FAILED previews of the given failure reason codes back to PENDING, so the next maintenance makes them again'
)]
class DriveDerivativesRetryFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:derivatives:retry-failed';

    /** The most blob ids the command lists */
    public const int MAX_LISTED_BLOB_IDS = 200;

    protected function configure(): void
    {
        $this
            ->addOption('reason', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Failure reason codes to retry, several or comma separated (e.g. RENDER_PROCESS_DIED,ATTEMPTS_EXHAUSTED,UNDECODABLE)')
            ->addOption('blob', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these blob ids, several or comma separated')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'List the blobs that would be retried, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(600);
        // a command of the service runs as SYSTEM (DriveCallContextService's default without a verified context)
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $failureReasonCodes = static::splitOptionValues((array)$input->getOption('reason'));
        $driveBlobIds = array_map('intval', static::splitOptionValues((array)$input->getOption('blob')));
        try {
            $driveBlobDerivatives = $this->getDriveBlobDerivativesService()->retryFailedDerivatives($failureReasonCodes, $driveBlobIds, $isDryRun);
            $blobIdsByReason = [];
            foreach ($driveBlobDerivatives->getElements() as $driveBlobDerivative) {
                $blobIdsByReason[(string)$driveBlobDerivative->failureReasonCode][(int)$driveBlobDerivative->driveBlobId] = (int)$driveBlobDerivative->driveBlobId;
            }
            $blobCount = 0;
            foreach ($blobIdsByReason as $failureReasonCode => $blobIds) {
                $blobCount += count($blobIds);
                $listedBlobIds = array_slice(array_values($blobIds), 0, self::MAX_LISTED_BLOB_IDS);
                $symfonyStyle->text(sprintf(
                    '%s: %d blobs%s: %s%s',
                    $failureReasonCode,
                    count($blobIds),
                    $isDryRun ? ' would be retried' : ' retried',
                    implode(', ', $listedBlobIds),
                    count($blobIds) > count($listedBlobIds) ? ', …' : ''
                ));
            }
            $symfonyStyle->success(sprintf(
                '%d derivatives of %d blobs %s.',
                $driveBlobDerivatives->count(),
                $blobCount,
                $isDryRun ? 'would go back to PENDING (dry run)' : 'back to PENDING: the next app:drive:maintain sends their jobs'
            ));
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * The values of a repeatable option, each also comma separated
     *
     * @param string[] $optionValues
     * @return string[]
     */
    public static function splitOptionValues(array $optionValues): array
    {
        $values = [];
        foreach ($optionValues as $optionValue) {
            foreach (explode(',', (string)$optionValue) as $value) {
                if (trim($value) !== '') {
                    $values[] = trim($value);
                }
            }
        }
        return array_values(array_unique($values));
    }

    protected function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }
}

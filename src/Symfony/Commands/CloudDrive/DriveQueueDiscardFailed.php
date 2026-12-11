<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Discards failed drive jobs from `drive_failed` for good (docs/operations.md › Job queue › Failed jobs): the drive's
 * replacement of `messenger:failed:remove`, which would delete a row and leave its uuid without a ledger entry (a
 * saved copy could still run once; the transport refuses it with exit 70).
 *
 * The uuid of a row that verifies goes into the replay ledger as DISCARDED and its failure counts as completed
 * ({@see DriveControlStoreService::discardFailedJob()}), then the row is deleted: every copy is refused REPLAYED, no
 * retry and no age exemption remain. A row that verifies under no key (a forged or legacy row) can never run and is
 * deleted without a ledger entry.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Discards failed drive jobs for good: their uuid into the replay ledger, then the row deleted (replaces messenger:failed:remove for the drive queues)')]
class DriveQueueDiscardFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:discard-failed';

    public const string OUTCOME_DISCARDED = 'discarded';

    public const string OUTCOME_DELETED_UNVERIFIED = 'deletedUnverified';

    public const string OUTCOME_NOT_FOUND = 'notFound';

    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The id of a failed row (repeatable; messenger:failed:show lists them)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every row of drive_failed')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Say what would be discarded, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $messageIds = array_values(array_filter(array_map('strval', (array)$input->getOption('id')), static fn (string $messageId): bool => ctype_digit($messageId)));
        $isDiscardingAll = (bool)$input->getOption('all');
        $isDryRun = (bool)$input->getOption('dryRun');
        if (($messageIds === []) === !$isDiscardingAll) {
            $symfonyStyle->error('Name the rows with --id, or give --all (not both).');
            return Command::INVALID;
        }
        $failedConnection = DriveDoctrineTransportFactory::createConnection(DriveDoctrineTransportFactory::DSN_SCHEME . 'default?queue_name=' . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        // never the container's serializer: Symfony may decorate transport serializers with its own signing
        $driveQueueSerializer = new DriveQueueSerializer();
        $rows = [];
        if ($isDiscardingAll) {
            $rows = $failedConnection->findRawRows();
        } else {
            foreach ($messageIds as $messageId) {
                $foundRows = $failedConnection->findRawRows(1, $messageId);
                $rows[] = $foundRows[0] ?? ['id' => $messageId, 'body' => null, 'headers' => []];
            }
        }
        $outcomeCounts = [self::OUTCOME_DISCARDED => 0, self::OUTCOME_DELETED_UNVERIFIED => 0, self::OUTCOME_NOT_FOUND => 0];
        try {
            foreach ($rows as $row) {
                $outcomeCounts[$this->discardRow($failedConnection, $driveQueueSerializer, $row, $isDryRun, $output)]++;
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable::class . ': ' . $throwable->getMessage());
            return Command::FAILURE;
        }
        $symfonyStyle->text(sprintf(
            '%d %s, %d that verify under no key %s, %d not found in %s.',
            $outcomeCounts[self::OUTCOME_DISCARDED],
            $isDryRun ? 'would be discarded' : 'discarded (uuid in the ledger)',
            $outcomeCounts[self::OUTCOME_DELETED_UNVERIFIED],
            $isDryRun ? 'would be deleted' : 'deleted',
            $outcomeCounts[self::OUTCOME_NOT_FOUND],
            DriveDoctrineTransportFactory::FAILED_QUEUE_NAME
        ));
        if ($outcomeCounts[self::OUTCOME_NOT_FOUND] > 0) {
            $symfonyStyle->warning('Not every named row was found.');
            return Command::FAILURE;
        }
        $symfonyStyle->success($isDryRun ? 'Dry run done.' : 'Failed jobs discarded.');
        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $row a raw row of drive_failed with decoded headers (internal helper input)
     * @return string one of the OUTCOME_* constants
     * @throws Throwable the control store did not record the discard: the row stays
     */
    protected function discardRow(DriveDoctrineConnection $failedConnection, DriveQueueSerializer $driveQueueSerializer, array $row, bool $isDryRun, OutputInterface $output): string
    {
        $messageId = (string)$row['id'];
        if (!is_string($row['body'] ?? null)) {
            $output->writeln("  {$messageId}: not in " . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
            return self::OUTCOME_NOT_FOUND;
        }
        $headers = is_array($row['headers'] ?? null) ? $row['headers'] : [];
        try {
            $identity = $driveQueueSerializer->decode(['body' => $row['body'], 'headers' => $headers])->last(DriveMessageIdentityStamp::class);
        } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
            $identity = null;
            $output->writeln("  {$messageId}: {$driveQueueRowRefusedException->reasonCode}, it can never run: deleted without a ledger entry");
        }
        if ($identity instanceof DriveMessageIdentityStamp) {
            $output->writeln("  {$messageId}: {$identity->uuid} (origin {$identity->originUuid}) discarded");
            if (!$isDryRun) {
                /** @var DriveControlStoreService $driveControlStoreService */
                $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
                // the ledger entry first: a delete that fails after it leaves a row that is refused REPLAYED
                $driveControlStoreService->discardFailedJob($identity->uuid);
            }
        }
        if (!$isDryRun) {
            $failedConnection->ack($messageId);
        }
        return $identity instanceof DriveMessageIdentityStamp ? self::OUTCOME_DISCARDED : self::OUTCOME_DELETED_UNVERIFIED;
    }
}

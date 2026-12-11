<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDeliveryCountStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueReceiptStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceivedStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Throwable;

/**
 * Sends failed drive jobs from `drive_failed` back to their queue (docs/operations.md › Job queue › Failed jobs): the
 * drive's replacement of `messenger:failed:retry`, which cannot run a drive job (it hands the worker an envelope
 * without a lease, so no replay, age or death check could run; the consumer refuses it and ends).
 *
 * - **Authorization from the control store only.** A row is retried only when the control store holds its failure
 *   (`failures`, keyed by the failed row's uuid, written by the consumer that moved it there:
 *   {@see DriveControlStoreService::recordFailure()}); the row's `X-Drive-Refusal` header is not under the MAC and is
 *   never read for this. The authorization is consumed atomically and once
 *   ({@see DriveControlStoreService::consumeRetryAuthorization()}): a saved copy of a retried row, a saved completed
 *   job inserted into `drive_failed`, a refused replay whose header was removed all have none and stay.
 * - **A new delivery.** The row is verified (MAC), stripped of its failure stamps and signed again: a new uuid, the
 *   same origin (its deaths still count), sent now, to the queue the control store recorded; move and delete are one
 *   transaction ({@see DriveDoctrineConnection::moveToQueue()}); a consumer then runs it under a lease.
 * - A job refused as REPEATED_WORKER_DEATH is authorized for a retry naming it (`--id`, never `--all`); its deaths are
 *   forgotten (the operator's decision after a fix).
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Sends failed drive jobs back to their queue as a new delivery (replaces messenger:failed:retry for the drive queues)')]
class DriveQueueRetryFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:retry-failed';

    public const string OUTCOME_RETRIED = 'retried';

    public const string OUTCOME_NOT_AUTHORIZED = 'notAuthorized';

    public const string OUTCOME_UNVERIFIED = 'unverified';

    public const string OUTCOME_NOT_FOUND = 'notFound';

    /** The stamps of a failure and of the failed row's delivery: a retry starts without them */
    public const array FAILURE_STAMP_CLASSES = [
        SentToFailureTransportStamp::class,
        ErrorDetailsStamp::class,
        RedeliveryStamp::class,
        DelayStamp::class,
        TransportMessageIdStamp::class,
        DoctrineReceivedStamp::class,
        DriveDeliveryCountStamp::class,
        DriveQueueReceiptStamp::class,
    ];

    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The id of a failed row (repeatable; messenger:failed:show lists them)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every failed row the control store authorizes for a retry')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Say what would be retried, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $messageIds = array_values(array_filter(array_map('strval', (array)$input->getOption('id')), static fn (string $messageId): bool => ctype_digit($messageId)));
        $isRetryingAll = (bool)$input->getOption('all');
        $isDryRun = (bool)$input->getOption('dryRun');
        if (($messageIds === []) === !$isRetryingAll) {
            $symfonyStyle->error('Name the rows with --id, or give --all (not both).');
            return Command::INVALID;
        }
        $failedConnection = DriveDoctrineTransportFactory::createConnection(DriveDoctrineTransportFactory::DSN_SCHEME . 'default?queue_name=' . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        // never the container's serializer: Symfony may decorate transport serializers with its own signing
        $driveQueueSerializer = new DriveQueueSerializer();
        $rows = [];
        if ($isRetryingAll) {
            $rows = $failedConnection->findRawRows();
        } else {
            foreach ($messageIds as $messageId) {
                $foundRows = $failedConnection->findRawRows(1, $messageId);
                $rows[] = $foundRows[0] ?? ['id' => $messageId, 'body' => null, 'headers' => []];
            }
        }
        $outcomeCounts = [self::OUTCOME_RETRIED => 0, self::OUTCOME_NOT_AUTHORIZED => 0, self::OUTCOME_UNVERIFIED => 0, self::OUTCOME_NOT_FOUND => 0];
        try {
            foreach ($rows as $row) {
                $outcome = $this->retryRow($failedConnection, $driveQueueSerializer, $row, !$isRetryingAll, $isDryRun, $output);
                $outcomeCounts[$outcome]++;
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable::class . ': ' . $throwable->getMessage());
            return Command::FAILURE;
        }
        $symfonyStyle->text(sprintf(
            '%d %s, %d without a retry authorization in the control store (left), %d that verify under no key, %d not found in %s.',
            $outcomeCounts[self::OUTCOME_RETRIED],
            $isDryRun ? 'would be retried' : 'retried as a new delivery',
            $outcomeCounts[self::OUTCOME_NOT_AUTHORIZED],
            $outcomeCounts[self::OUTCOME_UNVERIFIED],
            $outcomeCounts[self::OUTCOME_NOT_FOUND],
            DriveDoctrineTransportFactory::FAILED_QUEUE_NAME
        ));
        if ($outcomeCounts[self::OUTCOME_NOT_FOUND] > 0 || ($outcomeCounts[self::OUTCOME_UNVERIFIED] + $outcomeCounts[self::OUTCOME_NOT_AUTHORIZED] > 0 && !$isRetryingAll)) {
            $symfonyStyle->warning('Not every named row was retried.');
            return Command::FAILURE;
        }
        $symfonyStyle->success($isDryRun ? 'Dry run done.' : 'Failed jobs retried.');
        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $row a raw row of drive_failed with decoded headers (internal helper input)
     * @return string one of the OUTCOME_* constants
     * @throws Throwable
     */
    protected function retryRow(DriveDoctrineConnection $failedConnection, DriveQueueSerializer $driveQueueSerializer, array $row, bool $isNamed, bool $isDryRun, OutputInterface $output): string
    {
        $messageId = (string)$row['id'];
        if (!is_string($row['body'] ?? null)) {
            $output->writeln("  {$messageId}: not in " . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
            return self::OUTCOME_NOT_FOUND;
        }
        $headers = is_array($row['headers'] ?? null) ? $row['headers'] : [];
        try {
            $envelope = $driveQueueSerializer->decode(['body' => $row['body'], 'headers' => $headers]);
        } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
            $output->writeln("  {$messageId}: {$driveQueueRowRefusedException->reasonCode}, left");
            return self::OUTCOME_UNVERIFIED;
        }
        $identity = $envelope->last(DriveMessageIdentityStamp::class);
        if (!$identity instanceof DriveMessageIdentityStamp || !DriveQueueJsonCodec::isQueueMessageClass($envelope->getMessage()::class)) {
            $output->writeln("  {$messageId}: no drive job, left");
            return self::OUTCOME_UNVERIFIED;
        }
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        // encode() of an envelope with an identity: a new uuid, the same origin, sent now
        $retryEnvelope = $driveQueueSerializer->encode($envelope->withoutAll(...self::FAILURE_STAMP_CLASSES));
        $retriedAsUuid = (string)$driveQueueSerializer->decode($retryEnvelope)->last(DriveMessageIdentityStamp::class)?->uuid;
        $driveQueueFailure = $isDryRun
            ? $driveControlStoreService->findRetryableFailure($identity->uuid, $isNamed)
            : $driveControlStoreService->consumeRetryAuthorization($identity->uuid, $isNamed, $retriedAsUuid);
        if ($driveQueueFailure === null || !in_array($driveQueueFailure->queueName, DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS[$envelope->getMessage()::class] ?? [], true)) {
            $output->writeln("  {$messageId}: no retry authorization in the control store (refused, retried before, or not moved there by a consumer), left");
            return self::OUTCOME_NOT_AUTHORIZED;
        }
        $isForgettingDeaths = $driveQueueFailure->reason === DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH;
        $output->writeln(sprintf('  %s: %s → %s (origin %s, %s)%s', $messageId, $envelope->getMessage()::class, $driveQueueFailure->queueName, $identity->originUuid, $driveQueueFailure->reason, $isForgettingDeaths ? ', its deaths forgotten' : ''));
        if ($isDryRun) {
            return self::OUTCOME_RETRIED;
        }
        if ($isForgettingDeaths) {
            $driveControlStoreService->forgetDeathsOfJob($driveQueueFailure->queueName, $identity->originUuid);
        }
        try {
            $failedConnection->moveToQueue($messageId, $retryEnvelope, $driveQueueFailure->queueName);
        } catch (Throwable $throwable) {
            // the move rolled back: the row is still in drive_failed, so its authorization is given back
            $driveControlStoreService->restoreRetryAuthorization($identity->uuid, $retriedAsUuid);
            throw $throwable;
        }
        return self::OUTCOME_RETRIED;
    }
}

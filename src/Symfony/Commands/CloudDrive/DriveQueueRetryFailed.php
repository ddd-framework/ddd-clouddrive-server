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
use Symfony\Component\Messenger\Envelope;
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
 * The row is verified (MAC), stripped of its failure stamps and signed again as a **new delivery**: a new uuid (the
 * failed uuid stays in the replay ledger), the same origin (its deaths still count), sent now. Move and delete are one
 * transaction ({@see DriveDoctrineConnection::moveToQueue()}); the consumers then run it under a lease like any job.
 *
 * - A row a consumer **refused** (header {@see DriveDoctrineConnection::REFUSAL_HEADER}: forged, replayed, oversized,
 *   legacy, of another queue) is never retried: a replayed copy would run as a new delivery. A 1.0.x row goes through
 *   `app:drive:queue:resign --convertLegacyRows`.
 * - The one exception: a job refused as REPEATED_WORKER_DEATH, when named with `--id` (never with `--all`); its deaths
 *   are forgotten (the control store must be available), the operator's decision after a fix.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Sends failed drive jobs back to their queue as a new delivery (replaces messenger:failed:retry for the drive queues)')]
class DriveQueueRetryFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:retry-failed';

    public const string OUTCOME_RETRIED = 'retried';

    public const string OUTCOME_REFUSED_ROW = 'refusedRow';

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
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every failed row that was not refused')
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
        $outcomeCounts = [self::OUTCOME_RETRIED => 0, self::OUTCOME_REFUSED_ROW => 0, self::OUTCOME_UNVERIFIED => 0, self::OUTCOME_NOT_FOUND => 0];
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
            '%d %s, %d refused by a consumer (never retried), %d that verify under no key, %d not found in %s.',
            $outcomeCounts[self::OUTCOME_RETRIED],
            $isDryRun ? 'would be retried' : 'retried as a new delivery',
            $outcomeCounts[self::OUTCOME_REFUSED_ROW],
            $outcomeCounts[self::OUTCOME_UNVERIFIED],
            $outcomeCounts[self::OUTCOME_NOT_FOUND],
            DriveDoctrineTransportFactory::FAILED_QUEUE_NAME
        ));
        if ($outcomeCounts[self::OUTCOME_NOT_FOUND] > 0 || ($outcomeCounts[self::OUTCOME_UNVERIFIED] + $outcomeCounts[self::OUTCOME_REFUSED_ROW] > 0 && !$isRetryingAll)) {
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
        $refusalReason = $headers[DriveDoctrineConnection::REFUSAL_HEADER] ?? null;
        $isForgettingDeaths = $refusalReason === DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH && $isNamed;
        if ($refusalReason !== null && !$isForgettingDeaths) {
            $output->writeln("  {$messageId}: refused by a consumer ({$refusalReason}), never retried");
            return self::OUTCOME_REFUSED_ROW;
        }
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
        $targetQueueName = static::findTargetQueueOfEnvelope($envelope);
        $output->writeln(sprintf('  %s: %s → %s (origin %s)%s', $messageId, $envelope->getMessage()::class, $targetQueueName, $identity->originUuid, $isForgettingDeaths ? ', its deaths forgotten' : ''));
        if ($isDryRun) {
            return self::OUTCOME_RETRIED;
        }
        if ($isForgettingDeaths) {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $driveControlStoreService->forgetDeathsOfJob($targetQueueName, $identity->originUuid);
        }
        // encode() of an envelope with an identity: a new uuid, the same origin, sent now
        $failedConnection->moveToQueue($messageId, $driveQueueSerializer->encode($envelope->withoutAll(...self::FAILURE_STAMP_CLASSES)), $targetQueueName);
        return self::OUTCOME_RETRIED;
    }

    /**
     * The queue a failed job goes back to: the transport it failed on (when that queue takes its class), else the
     * queue of its class.
     */
    public static function findTargetQueueOfEnvelope(Envelope $envelope): string
    {
        $originalReceiverName = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();
        if (is_string($originalReceiverName) && $originalReceiverName !== DriveDoctrineTransportFactory::FAILED_QUEUE_NAME
            && in_array($originalReceiverName, DriveDoctrineTransportFactory::QUEUE_NAMES, true)
            && DriveQueueJsonCodec::isMessageClassOfQueue($envelope->getMessage()::class, $originalReceiverName)) {
            return $originalReceiverName;
        }
        return DriveQueueResign::findQueueOfEnvelope($envelope);
    }
}

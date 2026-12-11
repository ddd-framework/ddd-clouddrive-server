<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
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
 * Puts failed drive jobs from `drive_failed` back into their queue (docs/operations.md › Job queue › Failed jobs): the
 * drive's replacement of `messenger:failed:retry`, which cannot run a drive job (it hands the worker an envelope
 * without a lease, so no replay, age or death check could run; the consumer refuses it and ends).
 *
 * - **The same identity.** The row goes back with exactly its signed bytes: same uuid, same MAC, no re-encode (only
 *   the unsigned `X-Drive-Refusal` and delivery count headers are dropped); move and delete are one transaction
 *   ({@see DriveDoctrineConnection::moveToQueue()}). The replay ledger is the only once-only guard: a uuid enters it
 *   when it completes, every copy of one uuid is serialised by the per-uuid lock, so two retries, a saved copy put
 *   back, or a move whose commit answer was lost still run the job once.
 * - **Authorization from the control store only.** A row is moved only when the control store holds a failure for
 *   its uuid that has not completed since ({@see DriveControlStoreService::recordFailure()}, written by the consumer
 *   that moved the row there); its header is never read for this. Using it is idempotent
 *   ({@see DriveControlStoreService::useRetryAuthorization()}): an interrupted retry leaves the row retryable.
 * - A job refused as REPEATED_WORKER_DEATH is moved only by a retry naming it (`--id`, never `--all`); its deaths are
 *   forgotten first (the operator's decision after a fix).
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Puts failed drive jobs back into their queue with their identity (replaces messenger:failed:retry for the drive queues)')]
class DriveQueueRetryFailed extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:retry-failed';

    public const string OUTCOME_RETRIED = 'retried';

    public const string OUTCOME_NOT_AUTHORIZED = 'notAuthorized';

    public const string OUTCOME_UNVERIFIED = 'unverified';

    public const string OUTCOME_NOT_FOUND = 'notFound';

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
            $isDryRun ? 'would be retried' : 'put back into their queue',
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
        $driveQueueFailure = $isDryRun
            ? $driveControlStoreService->findRetryableFailure($identity->uuid, $isNamed)
            : $driveControlStoreService->useRetryAuthorization($identity->uuid, $isNamed);
        if ($driveQueueFailure === null || !in_array($driveQueueFailure->queueName, DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS[$envelope->getMessage()::class] ?? [], true)) {
            $output->writeln("  {$messageId}: no retry authorization in the control store (refused, completed since, or not moved there by a consumer), left");
            return self::OUTCOME_NOT_AUTHORIZED;
        }
        $isForgettingDeaths = $driveQueueFailure->reason === DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH;
        $output->writeln(sprintf('  %s: %s %s → %s (origin %s, %s)%s', $messageId, $envelope->getMessage()::class, $identity->uuid, $driveQueueFailure->queueName, $identity->originUuid, $driveQueueFailure->reason, $isForgettingDeaths ? ', its deaths forgotten' : ''));
        if ($isDryRun) {
            return self::OUTCOME_RETRIED;
        }
        if ($isForgettingDeaths) {
            $driveControlStoreService->forgetDeathsOfJob($driveQueueFailure->queueName, $identity->originUuid);
        }
        // exactly the signed bytes: only the headers outside the MAC are dropped
        unset($headers[DriveDoctrineConnection::REFUSAL_HEADER], $headers[DriveDoctrineConnection::DELIVERY_COUNT_HEADER]);
        $this->moveRowToQueue($failedConnection, $messageId, ['body' => $row['body'], 'headers' => $headers], $driveQueueFailure->queueName);
        return self::OUTCOME_RETRIED;
    }

    /**
     * Moves the row's signed bytes to its queue (insert and delete in one transaction). An error here leaves the row
     * in `drive_failed` (rolled back: retry it again) or already in its queue (committed, the answer lost): either way
     * the uuid runs once.
     *
     * @param array<string, mixed> $encodedEnvelope the row's `body` and signed `headers` (internal helper input)
     */
    protected function moveRowToQueue(DriveDoctrineConnection $failedConnection, string $messageId, array $encodedEnvelope, string $targetQueueName): void
    {
        $failedConnection->moveToQueue($messageId, $encodedEnvelope, $targetQueueName);
    }
}

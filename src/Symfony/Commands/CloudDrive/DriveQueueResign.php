<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveBlobMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveTextMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskMessage;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueLegacyRowDecoder;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Throwable;

/**
 * Converts and re-signs the rows of the job queue (docs/operations.md › Job queue), in place (same id, queue and
 * availability):
 *
 * - a row signed with a queue key that still verifies but no longer signs (a rotation of
 *   `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`) is signed with the current key, keeping its identity (uuid, origin, sentAt:
 *   the replay ledger and the maximum age still apply to it);
 * - a row whose MAC verifies under no key is left as it is and counted (a consumer refuses it);
 * - a row of 1.0.x (PHP-serialized, unsigned) is left as it is and counted, unless `--convertLegacyRows` (the one-off
 *   step of the 2.0.0 upgrade): then it is read once through {@see DriveQueueLegacyRowDecoder} (an allow-list of
 *   classes) and written as a signed JSON row, and one that a 2.0.0 consumer had already moved to `drive_failed` as
 *   LEGACY_FORMAT goes back to the queue of its message class. Never by default: an unsigned row proves nothing about
 *   its writer, so a later run (a key rotation) must not sign rows a holder of the database credentials inserted;
 * - `--returnLegacyRows` (a rollback to 1.0.x) only takes the 1.0.x rows a 2.0.0 consumer moved to `drive_failed` as
 *   LEGACY_FORMAT back to the queue of their message class, unchanged (a 1.0.x consumer reads them); signed rows are
 *   left.
 *
 * Rows a consumer holds (delivered within {@see IN_HAND_SECONDS}) are skipped. Run it after every key rotation, before
 * the old secret leaves the list.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Converts 1.0.x queue rows and re-signs rows of an old queue key with the current one')]
class DriveQueueResign extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:resign';

    public const int BATCH_SIZE = 200;

    /** The queue of a message class (a bulk ingest goes to drive_ingest_bulk) */
    public const array QUEUE_BY_MESSAGE_CLASS = [
        DriveIngestVersionMessage::class => 'drive_ingest',
        DriveOfficeRenditionMessage::class => 'drive_render',
        DriveSpaceTransferMessage::class => 'drive_transfer',
        DriveDeriveBlobMessage::class => 'drive_render',
        DriveDeriveTextMessage::class => 'drive_derive',
        DriveIndexTaskMessage::class => 'drive_index',
    ];

    public const int IN_HAND_SECONDS = 3600;

    public const string OPTION_CONVERT_LEGACY_ROWS = 'convertLegacyRows';

    public const string OPTION_RETURN_LEGACY_ROWS = 'returnLegacyRows';

    protected function configure(): void
    {
        $this
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count what would change, change nothing')
            ->addOption(self::OPTION_CONVERT_LEGACY_ROWS, null, InputOption::VALUE_NONE, 'Also convert 1.0.x rows to signed rows (once, at the upgrade to 2.0.0)')
            ->addOption(self::OPTION_RETURN_LEGACY_ROWS, null, InputOption::VALUE_NONE, 'Only take 1.0.x rows refused as LEGACY_FORMAT back to their queue, unchanged (rollback to 1.0.x)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $isConvertingLegacyRows = (bool)$input->getOption(self::OPTION_CONVERT_LEGACY_ROWS);
        $isReturningLegacyRows = (bool)$input->getOption(self::OPTION_RETURN_LEGACY_ROWS);
        if ($isConvertingLegacyRows && $isReturningLegacyRows) {
            $symfonyStyle->error(sprintf('--%s and --%s exclude each other.', self::OPTION_CONVERT_LEGACY_ROWS, self::OPTION_RETURN_LEGACY_ROWS));
            return Command::INVALID;
        }
        // never the container's service: Symfony may decorate transport serializers with its own signing
        $driveQueueSerializer = new DriveQueueSerializer();
        $driveQueueLegacyRowDecoder = new DriveQueueLegacyRowDecoder();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $currentKeyId = $driveQueueSerializer->getCurrentKeyId();
        $convertedLegacyRows = 0;
        $returnedLegacyRows = 0;
        $leftLegacyRows = 0;
        $resignedRows = 0;
        $currentRows = 0;
        $unverifiedRows = 0;
        $skippedInHandRows = 0;
        $lastMessageId = 0;
        try {
            while (true) {
                $messageIds = $connection->fetchFirstColumn(
                    sprintf('SELECT id FROM %s WHERE id > ? ORDER BY id ASC LIMIT %d', DriveDoctrineTransportFactory::TABLE_NAME, self::BATCH_SIZE),
                    [$lastMessageId]
                );
                if ($messageIds === []) {
                    break;
                }
                foreach ($messageIds as $messageId) {
                    $lastMessageId = (int)$messageId;
                    $outcome = $this->convertRow($connection, (string)$messageId, $driveQueueSerializer, $driveQueueLegacyRowDecoder, $currentKeyId, $isDryRun, $isConvertingLegacyRows, $isReturningLegacyRows);
                    match ($outcome) {
                        'legacy' => $convertedLegacyRows++,
                        'legacyReturned' => $returnedLegacyRows++,
                        'legacyLeft' => $leftLegacyRows++,
                        'resigned' => $resignedRows++,
                        'current' => $currentRows++,
                        'inHand' => $skippedInHandRows++,
                        default => $unverifiedRows++,
                    };
                }
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable::class . ': ' . $throwable->getMessage());
            return Command::FAILURE;
        }
        $symfonyStyle->text(sprintf(
            '%d rows of 1.0.x %s, %d %s to their queue, %d left as they are (%s), %d %s with the current key %s, %d already current, %d held by a consumer (skipped), %d that verify under no key (left; a consumer refuses them).',
            $convertedLegacyRows,
            $isDryRun ? 'would be converted' : 'converted',
            $returnedLegacyRows,
            $isDryRun ? 'would be returned' : 'returned',
            $leftLegacyRows,
            $isConvertingLegacyRows ? 'not readable' : '--' . self::OPTION_CONVERT_LEGACY_ROWS . ' converts them',
            $resignedRows,
            $isDryRun ? 'would be re-signed' : 're-signed',
            $currentKeyId,
            $currentRows,
            $skippedInHandRows,
            $unverifiedRows
        ));
        $symfonyStyle->success($isDryRun ? 'Dry run done.' : 'Queue rows signed with the current key.');
        return Command::SUCCESS;
    }

    /**
     * @return string legacy, legacyReturned, legacyLeft, resigned, current, inHand or unverified
     * @throws Throwable
     */
    protected function convertRow(Connection $connection, string $messageId, DriveQueueSerializer $driveQueueSerializer, DriveQueueLegacyRowDecoder $driveQueueLegacyRowDecoder, string $currentKeyId, bool $isDryRun, bool $isConvertingLegacyRows = false, bool $isReturningLegacyRows = false): string
    {
        $connection->beginTransaction();
        try {
            $row = $connection->fetchAssociative(
                sprintf('SELECT id, body, headers, queue_name, delivered_at FROM %s WHERE id = ? FOR UPDATE SKIP LOCKED', DriveDoctrineTransportFactory::TABLE_NAME),
                [$messageId]
            );
            if ($row === false) {
                $connection->commit();
                return 'inHand';
            }
            $queueName = (string)$row['queue_name'];
            if ($queueName !== DriveDoctrineTransportFactory::FAILED_QUEUE_NAME && $row['delivered_at'] !== null && strtotime((string)$row['delivered_at'] . ' UTC') > time() - self::IN_HAND_SECONDS) {
                $connection->commit();
                return 'inHand';
            }
            $headers = json_decode((string)$row['headers'], true, 4);
            $headers = is_array($headers) ? $headers : [];
            $encodedEnvelope = ['body' => (string)$row['body'], 'headers' => $headers];
            $targetQueueName = $queueName;
            $isRefusedAsLegacy = ($headers[DriveDoctrineConnection::REFUSAL_HEADER] ?? null) === DriveQueueRowRefusedException::REASON_LEGACY_FORMAT;
            if (DriveQueueSerializer::isLegacyRow($encodedEnvelope)) {
                if ($isReturningLegacyRows && $isRefusedAsLegacy) {
                    $envelope = $driveQueueLegacyRowDecoder->decodeLegacyBody((string)$row['body']);
                    unset($headers[DriveDoctrineConnection::REFUSAL_HEADER]);
                    if (!$isDryRun) {
                        $connection->executeStatement(
                            sprintf('UPDATE %s SET headers = ?, queue_name = ?, delivered_at = NULL WHERE id = ?', DriveDoctrineTransportFactory::TABLE_NAME),
                            [json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), static::findQueueOfEnvelope($envelope), $messageId]
                        );
                    }
                    $connection->commit();
                    return 'legacyReturned';
                }
                if (!$isConvertingLegacyRows) {
                    $connection->commit();
                    return 'legacyLeft';
                }
                $envelope = $driveQueueLegacyRowDecoder->decodeLegacyBody((string)$row['body']);
                if ($isRefusedAsLegacy) {
                    $targetQueueName = static::findQueueOfEnvelope($envelope);
                }
                $outcome = 'legacy';
            } elseif ($isReturningLegacyRows) {
                $connection->commit();
                return 'current';
            } else {
                try {
                    $envelope = $driveQueueSerializer->decode($encodedEnvelope);
                } catch (DriveQueueRowRefusedException) {
                    $connection->commit();
                    return 'unverified';
                }
                if ($envelope->last(DriveMessageIdentityStamp::class)?->keyId === $currentKeyId) {
                    $connection->commit();
                    return 'current';
                }
                $outcome = 'resigned';
            }
            if (!$isDryRun) {
                // a converted 1.0.x row gets its first identity; a re-signed row keeps its own
                $signedEnvelope = $outcome === 'legacy' ? $driveQueueSerializer->encode($envelope) : $driveQueueSerializer->encodeKeepingIdentity($envelope);
                $connection->executeStatement(
                    sprintf('UPDATE %s SET body = ?, headers = ?, queue_name = ?, delivered_at = NULL WHERE id = ?', DriveDoctrineTransportFactory::TABLE_NAME),
                    [$signedEnvelope['body'], json_encode($signedEnvelope['headers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $targetQueueName, $messageId]
                );
            }
            $connection->commit();
            return $outcome;
        } catch (DriveQueueRowRefusedException) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            return 'unverified';
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    public static function findQueueOfEnvelope(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        if ($message instanceof DriveIngestVersionMessage && $message->isBulk) {
            return 'drive_ingest_bulk';
        }
        return self::QUEUE_BY_MESSAGE_CLASS[$message::class] ?? DriveDoctrineTransportFactory::FAILED_QUEUE_NAME;
    }
}

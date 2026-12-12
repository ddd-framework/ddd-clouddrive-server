<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransport;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueReceiptStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Libs\Config;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDeliveryCountStamp;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueLeaseLostException;
use DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueWorkerSubscriber;
use DDD\Tests\CloudDriveServer\Support\LostCommitAnswerDriveControlStoreService;
use DDD\Tests\CloudDriveServer\Support\SmallBatchDriveControlStoreService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueResign;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Doctrine\DBAL\Connection as DatabaseConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Throwable;
use RuntimeException;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use DDD\Tests\CloudDriveServer\Support\HookedDriveDoctrineTransport;
use DDD\Symfony\Commands\CloudDrive\DriveQueueRetryFailed;
use DDD\Symfony\Commands\CloudDrive\DriveQueueDiscardFailed;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnTimeLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Worker;
use DDD\Tests\CloudDriveServer\Support\InterruptedDriveQueueRetryFailed;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * The job queue's control (D2; docs/operations.md › Job queue) on the test PostgreSQL: leases, the replay ledger,
 * deaths per job, raw moves of refused rows, the legacy conversion, the degraded run without the control store.
 * A worker crash is simulated by leaving the row unacknowledged and moving its `delivered_at` behind the redeliver
 * timeout.
 */
class QueueControlTest extends ServerApiTestCase
{
    protected const string QUEUE_NAME = 'drive_render';

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        parent::tearDown();
    }

    public function testAnAckedRowIsInTheLedgerAndACopyOfItIsReplayed(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(11)));
        $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        $this->assertNotNull($driveQueueReceiptStamp?->leaseId, 'the fetch ran under a lease');
        $driveDoctrineTransport->ack($envelope);
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($driveQueueReceiptStamp->messageUuid));

        $copiedRowBody = $this->getDatabaseConnection()->fetchOne('SELECT body FROM messenger_messages WHERE id = ?', [$copiedRowId]);
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'the copy is never handed to a worker');
        $this->assertRefusedRaw($copiedRowId, DriveQueueRowRefusedException::REASON_REPLAYED, (string)$copiedRowBody);
        $this->assertSame('ACKED', $this->fetchLeaseOutcome($driveQueueReceiptStamp->leaseId));
    }

    public function testAForgedRowIsMovedRawToTheFailedQueue(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveSpaceTransferMessage(1)));
        // a holder of the database credentials changes the job (no queue key)
        $rowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages');
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET body = replace(body, '\"driveTransferId\":1', '\"driveTransferId\":2'), queue_name = ?", [self::QUEUE_NAME]);
        $forgedBody = (string)$this->getDatabaseConnection()->fetchOne('SELECT body FROM messenger_messages');
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $this->assertRefusedRaw($rowId, DriveQueueRowRefusedException::REASON_DECODE_REFUSED, $forgedBody);
        $this->assertSame(0, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.leases WHERE closed_at IS NULL'), 'the lease of the refused fetch is closed');
    }

    public function testAnOversizedRowIsNeverRead(): void
    {
        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES (?, '{\"type\":\"x\"}', ?, now(), now() - interval '1 minute')",
            [str_repeat('x', 70000), self::QUEUE_NAME]
        );
        $this->assertSame([], $this->receiveAll($this->createTransport()));
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $headers = json_decode((string)$this->getDatabaseConnection()->fetchOne('SELECT headers FROM messenger_messages'), true);
        $this->assertSame(['type' => 'x'], $headers, 'nothing of the row was read or rewritten');
    }

    public function testALegacyRowIsRefusedAndTheResignCommandBringsItBack(): void
    {
        $legacyRow = (new PhpSerializer())->encode(new Envelope(new DriveOfficeRenditionMessage(12), [new RedeliveryStamp(1)]));
        $this->insertRow($legacyRow['body'], ['type' => DriveOfficeRenditionMessage::class], self::QUEUE_NAME);
        $driveDoctrineTransport = $this->createTransport();
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'a 2.0.0 consumer never unserializes');
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));

        $commandTester = new CommandTester(new DriveQueueResign());
        $this->assertSame(0, $commandTester->execute([]));
        $this->assertStringContainsString('0 rows of 1.0.x converted', $commandTester->getDisplay());
        $this->assertStringContainsString('1 left as they are', $commandTester->getDisplay(), 'an unsigned row is never signed without the upgrade option');
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));

        $this->assertSame(0, $commandTester->execute(['--' . DriveQueueResign::OPTION_CONVERT_LEGACY_ROWS => true]));
        $this->assertStringContainsString('1 rows of 1.0.x converted', $commandTester->getDisplay());
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'back in the queue of its message class');
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertInstanceOf(DriveOfficeRenditionMessage::class, $envelope->getMessage());
        $this->assertSame(12, $envelope->getMessage()->driveFileVersionId);
        $this->assertSame(1, $envelope->last(RedeliveryStamp::class)?->getRetryCount());

        $commandTester->execute(['--' . DriveQueueResign::OPTION_CONVERT_LEGACY_ROWS => true]);
        $this->assertStringContainsString('0 rows of 1.0.x converted', $commandTester->getDisplay());
    }

    public function testARollbackReturnsRefusedLegacyRowsToTheirQueueUnchanged(): void
    {
        $legacyRow = (new PhpSerializer())->encode(new Envelope(new DriveOfficeRenditionMessage(19)));
        $this->insertRow($legacyRow['body'], [], self::QUEUE_NAME);
        $this->assertSame([], $this->receiveAll($this->createTransport()));
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));

        $commandTester = new CommandTester(new DriveQueueResign());
        $this->assertSame(Command::INVALID, $commandTester->execute(['--' . DriveQueueResign::OPTION_CONVERT_LEGACY_ROWS => true, '--' . DriveQueueResign::OPTION_RETURN_LEGACY_ROWS => true]));
        $this->assertSame(0, $commandTester->execute(['--' . DriveQueueResign::OPTION_RETURN_LEGACY_ROWS => true]));
        $this->assertStringContainsString('1 returned to their queue', $commandTester->getDisplay());
        $row = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers, queue_name FROM messenger_messages');
        $this->assertSame(self::QUEUE_NAME, $row['queue_name']);
        $this->assertSame($legacyRow['body'], $row['body'], 'unchanged: a 1.0.x consumer reads it');
        $this->assertArrayNotHasKey(DriveDoctrineConnection::REFUSAL_HEADER, json_decode($row['headers'], true));
    }

    public function testAResignKeepsTheIdentitySoACopyOfAHandledRowStaysRefused(): void
    {
        $oldSecret = base64_encode(random_bytes(32));
        $previousSecrets = (string)($_SERVER['CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS'] ?? '');
        try {
            $this->setSecrets($oldSecret);
            $driveDoctrineTransport = $this->createTransport();
            $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(20)));
            $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $handledUuid = (string)$envelope->last(DriveMessageIdentityStamp::class)?->uuid;
            $driveDoctrineTransport->ack($envelope);

            $this->setSecrets($previousSecrets . ',' . $oldSecret);
            $commandTester = new CommandTester(new DriveQueueResign());
            $commandTester->execute([]);
            $this->assertStringContainsString('1 re-signed', $commandTester->getDisplay());
            $resignedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE id = ?', [$copiedRowId]);
            $resignedEnvelope = (new DriveQueueSerializer())->decode(['body' => $resignedRow['body'], 'headers' => json_decode($resignedRow['headers'], true)]);
            $this->assertSame($handledUuid, $resignedEnvelope->last(DriveMessageIdentityStamp::class)?->uuid, 'a re-sign is no new send');

            $this->setSecrets($previousSecrets);
            $this->assertSame([], $this->receiveAll($this->createTransport()), 'the re-signed copy is still a replay');
            $this->assertRefusedRaw($copiedRowId, DriveQueueRowRefusedException::REASON_REPLAYED, null);
        } finally {
            $this->setSecrets($previousSecrets);
        }
    }

    public function testASignedJobMovedToAnotherQueueIsRefused(): void
    {
        $this->createTransport()->send(new Envelope(new DriveOfficeRenditionMessage(21)));
        $rowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages');
        // a holder of the database credentials moves a rendition into the ingest consumers (queue_name is not signed)
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET queue_name = 'drive_ingest'");
        $this->assertSame([], $this->receiveAll($this->createTransport('drive_ingest')));
        $this->assertRefusedRaw($rowId, DriveQueueRowRefusedException::REASON_DECODE_REFUSED, null);
        $this->assertTrue(DriveQueueJsonCodec::isMessageClassOfQueue(DriveIngestVersionMessage::class, 'drive_ingest_bulk'));
        $this->assertTrue(DriveQueueJsonCodec::isMessageClassOfQueue(DriveOfficeRenditionMessage::class, 'a_host_queue'));
    }

    public function testTheResignCommandResignsRowsOfAnOldKey(): void
    {
        $oldSecret = base64_encode(random_bytes(32));
        $previousSecrets = (string)($_SERVER['CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS'] ?? '');
        try {
            $this->setSecrets($oldSecret);
            $this->createTransport()->send(new Envelope(new DriveOfficeRenditionMessage(13)));
            $this->setSecrets($previousSecrets . ',' . $oldSecret);
            $commandTester = new CommandTester(new DriveQueueResign());
            $commandTester->execute([]);
            $this->assertStringContainsString('1 re-signed', $commandTester->getDisplay());
            $this->setSecrets($previousSecrets);
            $resignedEnvelope = $this->receiveOne($this->createTransport());
            $this->assertSame(13, $resignedEnvelope->getMessage()->driveFileVersionId, 'the old key may leave the list');
            $this->assertSame((new DriveQueueSerializer())->getCurrentKeyId(), $resignedEnvelope->last(DriveMessageIdentityStamp::class)?->keyId);
        } finally {
            $this->setSecrets($previousSecrets);
        }
    }

    public function testAJobThatKilledItsConsumerThreeTimesGoesToTheFailedQueue(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(14)));
        $rowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages');
        for ($deathNumber = 1; $deathNumber <= 3; $deathNumber++) {
            $envelope = $this->receiveOne($driveDoctrineTransport);
            // the consumer dies in HANDLE; its next child (or the reaper) records the death
            $this->assertSame($deathNumber, $this->getDriveControlStoreService()->recordDeathOfLease((string)$envelope->last(DriveQueueReceiptStamp::class)?->leaseId));
            $this->simulateWorkerCrash();
        }
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $this->assertRefusedRaw($rowId, DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH, null);
    }

    public function testARetryGetsANewUuidAndKeepsItsOriginAndDeaths(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(15)));
        $firstEnvelope = $this->receiveOne($driveDoctrineTransport);
        $firstReceipt = $firstEnvelope->last(DriveQueueReceiptStamp::class);
        // Messenger's retry: send the received envelope again, then ack the old row
        $driveDoctrineTransport->send($firstEnvelope->with(new RedeliveryStamp(1)));
        $driveDoctrineTransport->ack($firstEnvelope);
        $this->getDatabaseConnection()->executeStatement('UPDATE messenger_messages SET available_at = now() - interval \'1 minute\'');
        $retriedReceipt = $this->receiveOne($driveDoctrineTransport)->last(DriveQueueReceiptStamp::class);
        $this->assertNotSame($firstReceipt->messageUuid, $retriedReceipt->messageUuid, 'a retry is not a replay');
        $this->assertSame($firstReceipt->originUuid, $retriedReceipt->originUuid);
    }

    public function testALeaseWithoutAMessageIsNoDeathAndTheReaperRecordsGoneConsumers(): void
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $emptyLease = $driveControlStoreService->claimLease('gone-consumer', self::QUEUE_NAME, 10);
        $this->assertNull($this->fetchLeaseOutcome($emptyLease->leaseId), 'a lease without a message is never written');
        $this->assertNull($driveControlStoreService->recordDeathOfLease($emptyLease->leaseId), 'no job, no death');
        // an open empty lease 2.0.0 wrote (its consumer died in FETCH) is closed ABANDONED, no death of any job
        $legacyLeaseId = DriveMessageIdentityStamp::generateUuid();
        $this->getControlConnection()->executeStatement(
            "INSERT INTO drive_control.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline) VALUES (?, 'gone-consumer', 'default', ?, now(), now() + interval '10 seconds')",
            [$legacyLeaseId, self::QUEUE_NAME]
        );
        $this->assertNull($driveControlStoreService->recordDeathOfLease($legacyLeaseId), 'no job, no death');
        $this->assertSame(DriveQueueLease::OUTCOME_ABANDONED, $this->fetchLeaseOutcome($legacyLeaseId));

        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(16)));
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $leaseId = (string)$envelope->last(DriveQueueReceiptStamp::class)?->leaseId;
        $this->getControlConnection()->executeStatement("UPDATE drive_control.leases SET deadline = now() - interval '10 minutes' WHERE lease_id = ?", [$leaseId]);
        $this->assertSame(1, $driveControlStoreService->reapAbandonedLeases(60, 30));
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($leaseId));
        $this->assertSame(1, $driveControlStoreService->countDeaths(self::QUEUE_NAME, $envelope->last(DriveMessageIdentityStamp::class)->originUuid));
    }

    /**
     * An idle consumer writes nothing to the control store: no lease per empty poll, no row, no write transaction
     * (2.0.0 wrote a lease per poll and closed it RELEASED); a lease row exists only for a fetched message.
     */
    public function testAnIdleConsumerPollingWritesNothingToTheControlStore(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'the first poll checks the store (reads only)');
        $rowCountsBefore = $this->countControlStoreRows();
        $writeTransactionHorizonBefore = $this->fetchWriteTransactionHorizon();
        for ($pollIndex = 0; $pollIndex < 50; $pollIndex++) {
            $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        }
        $this->assertSame($rowCountsBefore, $this->countControlStoreRows(), 'no row per empty poll');
        $this->assertSame(0, $rowCountsBefore['leases'], 'no lease without a message');
        $this->assertSame($writeTransactionHorizonBefore, $this->fetchWriteTransactionHorizon(), 'no write transaction anywhere in the database');

        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(19)));
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $leaseRow = $this->getControlConnection()->fetchAssociative('SELECT message_uuid, outcome FROM drive_control.leases');
        $this->assertSame($envelope->last(DriveQueueReceiptStamp::class)->messageUuid, $leaseRow['message_uuid'], 'the lease was written with its message');
        $this->assertNull($leaseRow['outcome']);
        $driveDoctrineTransport->ack($envelope);
        $this->assertSame(1, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.leases'), 'one lease per message');
    }

    /**
     * A store that answers reads but refuses writes (a standby after a failover, a revoked right, a full disk) never
     * moves a job towards the delivery limit: the fetch it could not admit is released with its count as before, and
     * the consumer fetches nothing until the next availability check
     */
    public function testAStoreThatRefusesWritesLeavesTheDeliveryCountUnchanged(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(22)));
        $this->getDatabaseConnection()->executeStatement(
            "UPDATE messenger_messages SET headers = (headers::jsonb || jsonb_build_object(CAST(? AS text), '2'))::text",
            [DriveDoctrineConnection::DELIVERY_COUNT_HEADER]
        );
        $controlConnection = $this->getControlConnection();
        $controlConnection->executeStatement("CREATE FUNCTION drive_control.refuse_write() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'cannot execute INSERT in a read-only transaction' USING ERRCODE = '25006'; END \$\$");
        $controlConnection->executeStatement('CREATE TRIGGER refuse_write BEFORE INSERT ON drive_control.leases FOR EACH ROW EXECUTE FUNCTION drive_control.refuse_write()');
        try {
            for ($pollIndex = 0; $pollIndex < 10; $pollIndex++) {
                $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
            }
            $this->assertSame(DriveControlStoreUnavailableException::REASON_NOT_WRITABLE, $this->getDriveControlStoreService()->getUnavailableReasonCode());
            // a poll after every availability check, too: each fetch it cannot admit is given back
            for ($pollIndex = 0; $pollIndex < 3; $pollIndex++) {
                $this->getDriveControlStoreService()->forgetAvailability();
                $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
            }
            $this->assertSame('2', $this->fetchDeliveryCountHeader(), 'never counted as a delivery');
            $this->assertNull($this->getDatabaseConnection()->fetchOne('SELECT delivered_at FROM messenger_messages'), 'released, not held');
            $this->assertSame(0, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.leases'));
        } finally {
            $this->getControlConnection()->executeStatement('DROP TRIGGER IF EXISTS refuse_write ON drive_control.leases');
            $this->getControlConnection()->executeStatement('DROP FUNCTION IF EXISTS drive_control.refuse_write()');
        }
        $this->getDriveControlStoreService()->forgetAvailability();
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(3, $envelope->last(DriveDeliveryCountStamp::class)?->deliveryCount, 'the first admitted fetch is the third delivery');
    }

    /**
     * An attach whose commit answer was lost (the lease written, the consumer never told) is closed before the next
     * fetch: it never holds the row's uuid against its own consumer, nor ends as a death of a job that never ran
     */
    public function testALeaseWhoseAttachAnswerWasLostIsClosedBeforeTheNextFetch(): void
    {
        $lostCommitAnswerDriveControlStoreService = new LostCommitAnswerDriveControlStoreService();
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue(self::QUEUE_NAME);
        $hookedDriveDoctrineTransport->driveControlStoreServiceOverride = $lostCommitAnswerDriveControlStoreService;
        $hookedDriveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(23)));
        $this->assertSame([], $this->receiveAll($hookedDriveDoctrineTransport));
        $possiblyWrittenLeaseIds = $this->getDriveQueueConsumerService()->getPossiblyWrittenLeaseIds();
        $this->assertCount(1, $possiblyWrittenLeaseIds);
        $this->assertNull($this->fetchLeaseOutcome($possiblyWrittenLeaseIds[0]), 'written and open: the commit went through');
        $this->assertSame([], $this->receiveAll($hookedDriveDoctrineTransport), 'nothing fetched until the next availability check');

        $lostCommitAnswerDriveControlStoreService->isLosingCommitAnswers = false;
        $lostCommitAnswerDriveControlStoreService->forgetAvailability();
        $envelope = $this->receiveOne($hookedDriveDoctrineTransport);
        $this->assertSame(DriveQueueLease::OUTCOME_RELEASED, $this->fetchLeaseOutcome($possiblyWrittenLeaseIds[0]), 'closed before the fetch');
        $this->assertSame([], $this->getDriveQueueConsumerService()->getPossiblyWrittenLeaseIds());
        $this->assertSame(1, $envelope->last(DriveDeliveryCountStamp::class)?->deliveryCount);
        $hookedDriveDoctrineTransport->ack($envelope);
        $this->assertSame(0, $lostCommitAnswerDriveControlStoreService->countDeaths(self::QUEUE_NAME, $envelope->last(DriveMessageIdentityStamp::class)->originUuid));
    }

    /** A check that cannot reach the store throws: never "not replayed", "no deaths", "no exemption" or "not completed" */
    public function testTheChecksOfAFetchedRowThrowWhileTheStoreIsNotAvailable(): void
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $uuid = DriveMessageIdentityStamp::generateUuid();
        ServerTestDatabaseSchema::dropControlStore();
        try {
            $driveControlStoreService->forgetAvailability();
            foreach ([
                'isReplayed' => fn () => $driveControlStoreService->isReplayed($uuid),
                'countDeaths' => fn () => $driveControlStoreService->countDeaths(self::QUEUE_NAME, $uuid),
                'hasAgeExemption' => fn () => $driveControlStoreService->hasAgeExemption($uuid, 60),
                'isRowOfCompletedLease' => fn () => $driveControlStoreService->isRowOfCompletedLease('1', $uuid),
            ] as $checkName => $check) {
                $thrown = null;
                try {
                    $check();
                } catch (DriveQueueControlException $driveQueueControlException) {
                    $thrown = $driveQueueControlException;
                }
                $this->assertInstanceOf(DriveQueueControlException::class, $thrown, $checkName . ' answered without the store');
            }
        } finally {
            ServerTestDatabaseSchema::recreateControlStore();
            $driveControlStoreService->forgetAvailability();
        }
    }

    /**
     * The backlog prune walks the primary key once per run (keyset), runs after every other prune and never fails the
     * run: a failing batch leaves the other prunes done
     */
    public function testTheBacklogPruneRunsLastAndAFailureLeavesTheOtherPrunesDone(): void
    {
        $controlConnection = $this->getControlConnection();
        $controlConnection->executeStatement(
            "INSERT INTO drive_control.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline, closed_at, outcome)
             SELECT gen_random_uuid(), 'idle-consumer', 'default', ?, now(), now(), now(), 'RELEASED' FROM generate_series(1, 30)",
            [self::QUEUE_NAME]
        );
        $controlConnection->executeStatement("INSERT INTO drive_control.heartbeats (consumer_id, queue, phase, beat_at) VALUES ('pod-gone-long-ago', ?, 'IDLE', now() - interval '30 days')", [self::QUEUE_NAME]);
        $controlConnection->executeStatement("CREATE FUNCTION drive_control.refuse_delete() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'canceling statement due to statement timeout' USING ERRCODE = '57014'; END \$\$");
        $controlConnection->executeStatement('CREATE TRIGGER refuse_delete BEFORE DELETE ON drive_control.leases FOR EACH ROW EXECUTE FUNCTION drive_control.refuse_delete()');
        try {
            $this->assertSame(1, $this->getDriveControlStoreService()->pruneOldRecords(8 * 86400, 7 * 86400), 'the heartbeat went, the failing backlog batch is caught');
        } finally {
            $this->getControlConnection()->executeStatement('DROP TRIGGER IF EXISTS refuse_delete ON drive_control.leases');
            $this->getControlConnection()->executeStatement('DROP FUNCTION IF EXISTS drive_control.refuse_delete()');
        }
        $this->assertSame(30, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.leases'));
        $this->assertSame(30, $this->getDriveControlStoreService()->pruneClosedLeasesWithoutMessage());
    }

    /** The keyset pass of the backlog prune deletes every closed lease without a message over several batches */
    public function testTheBacklogPruneWalksSeveralBatchesOnce(): void
    {
        $this->getControlConnection()->executeStatement(
            "INSERT INTO drive_control.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline, closed_at, outcome)
             SELECT gen_random_uuid(), 'idle-consumer', 'default', ?, now(), now(), now(), 'RELEASED' FROM generate_series(1, 25)",
            [self::QUEUE_NAME]
        );
        $smallBatchDriveControlStoreService = new SmallBatchDriveControlStoreService();
        $this->assertSame(25, $smallBatchDriveControlStoreService->pruneClosedLeasesWithoutMessage(), 'batches of 4: seven batches, one pass');
        $this->assertSame(0, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.leases'));
    }

    /** A refused row and a replayed copy are moved without a lease row; only the handled message leaves one */
    public function testARefusedOrReplayedRowLeavesNoLease(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(20)));
        $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'the copy is refused');
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertSame([DriveQueueLease::OUTCOME_ACKED], $this->getControlConnection()->fetchFirstColumn('SELECT outcome FROM drive_control.leases'));
    }

    /**
     * The maintenance deletes closed leases without a message at once (the 2.0.0 backlog of RELEASED rows), in batches,
     * and keeps every lease with a message until its retention; stale heartbeats go after the retention
     */
    public function testThePruneDeletesClosedLeasesWithoutAMessageAtOnceAndKeepsTheOthers(): void
    {
        $controlConnection = $this->getControlConnection();
        $controlConnection->executeStatement(
            "INSERT INTO drive_control.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline, closed_at, outcome)
             SELECT gen_random_uuid(), 'idle-consumer', 'default', ?, now(), now(), now(), 'RELEASED' FROM generate_series(1, 25)",
            [self::QUEUE_NAME]
        );
        $openLegacyLeaseId = DriveMessageIdentityStamp::generateUuid();
        $controlConnection->executeStatement(
            "INSERT INTO drive_control.leases (lease_id, consumer_id, tenant_id, queue, admitted_at, deadline) VALUES (?, 'idle-consumer', 'default', ?, now(), now() + interval '1 minute')",
            [$openLegacyLeaseId, self::QUEUE_NAME]
        );
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(21)));
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $controlConnection->executeStatement(
            "INSERT INTO drive_control.heartbeats (consumer_id, queue, phase, beat_at) VALUES ('pod-gone-long-ago', ?, 'IDLE', now() - interval '30 days'), ('pod-alive', ?, 'IDLE', now())",
            [self::QUEUE_NAME, self::QUEUE_NAME]
        );

        $prunedRowCount = $this->getDriveControlStoreService()->pruneOldRecords(8 * 86400, 7 * 86400);
        $this->assertSame(26, $prunedRowCount, '25 empty leases and one stale heartbeat');
        $this->assertSame(
            [DriveQueueLease::OUTCOME_ACKED, null],
            $controlConnection->fetchFirstColumn('SELECT outcome FROM drive_control.leases ORDER BY outcome NULLS LAST'),
            'the handled message\'s lease stays for its retention, an open lease stays for the reaper'
        );
        $this->assertSame(['pod-alive'], $controlConnection->fetchFirstColumn('SELECT consumer_id FROM drive_control.heartbeats'));
    }

    public function testARowOlderThanTheMaximumAgeIsReplayed(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.queue.maxMessageAgeSeconds', 1);
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(17)));
        $rowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages');
        sleep(2);
        $this->assertSame([], $this->receiveAll($this->createTransport()));
        $this->assertRefusedRaw($rowId, DriveQueueRowRefusedException::REASON_REPLAYED, null);
    }

    public function testWithoutTheControlStoreNothingIsFetched(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(18)));
        ServerTestDatabaseSchema::dropControlStore();
        try {
            $this->getDriveControlStoreService()->forgetAvailability();
            $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'fail closed: no job without its replay checks');
            $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME));
            $this->assertNull($this->getDatabaseConnection()->fetchOne('SELECT delivered_at FROM messenger_messages'), 'the row was never taken');
        } finally {
            ServerTestDatabaseSchema::recreateControlStore();
        }
        $this->getDriveControlStoreService()->forgetAvailability();
        $this->assertSame(18, $this->receiveOne($driveDoctrineTransport)->getMessage()->driveFileVersionId, 'consumed once the store is back');
    }

    public function testAnAckWhoseControlStoreFailsKeepsTheRowUntilItsOutcomeIsRecorded(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(22)));
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.replay_ledger RENAME TO replay_ledger_away');
        $ackFailure = null;
        try {
            $driveDoctrineTransport->ack($envelope);
        } catch (Throwable $throwable) {
            $ackFailure = $throwable;
        } finally {
            $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.replay_ledger_away RENAME TO replay_ledger');
        }
        $this->assertNotNull($ackFailure, 'no ack without its ledger entry');
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'the row is kept: never deleted without its ledger entry');
        $this->assertFalse($this->getDriveControlStoreService()->isReplayed($driveQueueReceiptStamp->messageUuid));
        $this->assertNull($this->fetchLeaseOutcome($driveQueueReceiptStamp->leaseId), 'the lease stays open');

        // the successor counts the open lease once; the row comes back and is handled again (at least once)
        $this->getDriveControlStoreService()->recordDeathOfLease($driveQueueReceiptStamp->leaseId);
        $this->simulateWorkerCrash();
        $redeliveredEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame($driveQueueReceiptStamp->messageUuid, $redeliveredEnvelope->last(DriveQueueReceiptStamp::class)?->messageUuid);
        $driveDoctrineTransport->ack($redeliveredEnvelope);
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($driveQueueReceiptStamp->messageUuid));
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
    }

    public function testAControlStoreFailureRightAfterTheDeleteLosesNoLedgerEntry(): void
    {
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue(self::QUEUE_NAME);
        $hookedDriveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(23)));
        $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $copiedRowBody = (string)$this->getDatabaseConnection()->fetchOne('SELECT body FROM messenger_messages WHERE id = ?', [$copiedRowId]);
        $envelope = $this->receiveOne($hookedDriveDoctrineTransport);
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        $controlConnection = $this->getControlConnection();
        $hookedDriveDoctrineTransport->afterRowDelete = static function () use ($controlConnection): void {
            // the store breaks the moment the row is gone: any write after the delete would fail
            $controlConnection->executeStatement('ALTER TABLE drive_control.replay_ledger RENAME TO replay_ledger_away');
            $controlConnection->executeStatement('ALTER TABLE drive_control.leases RENAME TO leases_away');
        };
        try {
            $hookedDriveDoctrineTransport->ack($envelope);
        } finally {
            $controlConnection->executeStatement('ALTER TABLE IF EXISTS drive_control.replay_ledger_away RENAME TO replay_ledger');
            $controlConnection->executeStatement('ALTER TABLE IF EXISTS drive_control.leases_away RENAME TO leases');
        }
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($driveQueueReceiptStamp->messageUuid), 'recorded before the delete');
        $this->assertSame('ACKED', $this->fetchLeaseOutcome($driveQueueReceiptStamp->leaseId));
        $this->assertSame([], $this->receiveAll($this->createTransport()), 'the saved copy is never handled');
        $this->assertRefusedRaw($copiedRowId, DriveQueueRowRefusedException::REASON_REPLAYED, $copiedRowBody);
    }

    public function testARowWhoseOutcomeWasRecordedButNotDeletedIsDeletedWhenItComesBack(): void
    {
        $hookedDriveDoctrineTransport = HookedDriveDoctrineTransport::forQueue(self::QUEUE_NAME);
        $hookedDriveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(24)));
        $envelope = $this->receiveOne($hookedDriveDoctrineTransport);
        $hookedDriveDoctrineTransport->beforeRowDelete = static function (): void {
            throw new RuntimeException('the consumer died between the recorded outcome and the delete');
        };
        try {
            $hookedDriveDoctrineTransport->ack($envelope);
            $this->fail('the simulated death ends the ack');
        } catch (RuntimeException) {
        }
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($envelope->last(DriveQueueReceiptStamp::class)->messageUuid));
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->simulateWorkerCrash();
        $this->assertSame([], $this->receiveAll($this->createTransport()), 'handled once');
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME), 'the delete is finished');
        $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'nothing moved to drive_failed');
    }

    public function testAFailedJobKeepsItsUuidWithoutALedgerEntryAndIsPutBackWithExactlyItsSignedBytes(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(25)));
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $jobUuid = $receivedEnvelope->last(DriveMessageIdentityStamp::class)->uuid;
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $receivedEnvelope);
        $failedRow = $this->fetchRow($failedRowId);
        $this->assertSame($jobUuid, $this->decodeRow($failedRow)->last(DriveMessageIdentityStamp::class)->uuid, 'the failed row keeps the uuid that failed');
        $this->assertFalse($this->getDriveControlStoreService()->isReplayed($jobUuid), 'a failed handler writes no ledger entry');
        // a replayed copy refused into drive_failed: no authorization, never retried
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(26)));
        $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $this->assertRefusedRaw($copiedRowId, DriveQueueRowRefusedException::REASON_REPLAYED, null);

        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--id' => [$copiedRowId]]), 'a refused row is never retried');
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--all' => true]));
        $this->assertStringContainsString('1 put back into their queue, 1 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'the refused copy stays in drive_failed');
        $retriedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]);
        $this->assertSame($failedRow['body'], $retriedRow['body'], 'the same signed body');
        $this->assertSame(json_decode($failedRow['headers'], true)[DriveQueueSerializer::SIGNATURE_HEADER], json_decode($retriedRow['headers'], true)[DriveQueueSerializer::SIGNATURE_HEADER], 'the same MAC');

        $retriedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(25, $retriedEnvelope->getMessage()->driveFileVersionId);
        $this->assertSame($jobUuid, $retriedEnvelope->last(DriveMessageIdentityStamp::class)->uuid, 'the same identity');
        $this->assertNull($retriedEnvelope->last(SentToFailureTransportStamp::class), 'the worker gets it without its failure stamps');
        $this->assertNotNull($retriedEnvelope->last(DriveQueueReceiptStamp::class)?->leaseId, 'handled under a lease');
        $driveDoctrineTransport->ack($retriedEnvelope);
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($jobUuid), 'completed: in the ledger');
        $this->assertFalse($this->getDriveControlStoreService()->hasAgeExemption($jobUuid, 86400), 'the age exemption is used up');
    }

    public function testRetryEligibilityComesFromTheControlStoreNeverFromTheRowsHeader(): void
    {
        // a replayed copy refused into drive_failed, its refusal header then removed by a writer of the queue table
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(28)));
        $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET headers = (headers::jsonb - 'X-Drive-Refusal')::text WHERE id = ?", [$copiedRowId]);
        // a saved, completed job inserted straight into drive_failed (MAC unchanged)
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(29)));
        $savedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]);
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $this->insertRow($savedRow['body'], json_decode($savedRow['headers'], true), DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);

        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $commandTester->execute(['--all' => true]);
        $this->assertStringContainsString('0 put back into their queue, 2 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--id' => [$copiedRowId]]), 'named or not: no authorization, no retry');
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->assertSame(2, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'both stay in drive_failed');
    }

    public function testAFailureIsRecordedFromTheBytesInMemoryNeverFromARowSubstitutedInTheTable(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(111)));
        $completedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]);
        $completedUuid = $this->decodeRow($completedRow)->last(DriveMessageIdentityStamp::class)->uuid;
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        // the owner of the queue table swaps every row written to drive_failed for the saved, completed job 111
        $databaseConnection = $this->getDatabaseConnection();
        $databaseConnection->executeStatement(sprintf(<<<'SQL'
            CREATE FUNCTION drive_test_substitute_failed_row() RETURNS trigger LANGUAGE plpgsql AS $substitute$
            BEGIN
                IF NEW.queue_name = 'drive_failed' THEN
                    NEW.body := %s;
                    NEW.headers := %s;
                END IF;
                RETURN NEW;
            END $substitute$
            SQL, $databaseConnection->quote($completedRow['body']), $databaseConnection->quote($completedRow['headers'])));
        $databaseConnection->executeStatement('CREATE TRIGGER drive_test_substitute_failed_row BEFORE INSERT ON messenger_messages FOR EACH ROW EXECUTE FUNCTION drive_test_substitute_failed_row()');
        try {
            $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(222)));
            $failingEnvelope = $this->receiveOne($driveDoctrineTransport);
            $failingUuid = $failingEnvelope->last(DriveMessageIdentityStamp::class)->uuid;
            $this->failReceivedJob($driveDoctrineTransport, $failingEnvelope);
        } finally {
            $databaseConnection->executeStatement('DROP TRIGGER IF EXISTS drive_test_substitute_failed_row ON messenger_messages');
            $databaseConnection->executeStatement('DROP FUNCTION IF EXISTS drive_test_substitute_failed_row()');
        }
        $this->assertSame(
            [$failingUuid],
            $this->getDriveControlStoreService()->getConnection()->fetchFirstColumn('SELECT failed_uuid::text FROM drive_control.failures'),
            'the failure of the job that failed (222), never of the row the table now holds (111)'
        );
        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $commandTester->execute(['--all' => true]);
        $this->assertStringContainsString('0 put back into their queue, 1 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME), 'the completed job 111 is not put back');
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($completedUuid));
    }

    public function testASavedFailedRowPutStraightIntoTheWorkQueueRunsOnceBeforeAndNeverAfterTheRetryCompletes(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(31)));
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $savedFailedRow = $this->fetchRow($failedRowId);
        // before: a writer of the queue table puts the saved failed row F into the work queue, then the retry runs too
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $this->assertSame(2, $this->countRowsOfQueue(self::QUEUE_NAME), 'two copies of one uuid');
        $this->assertSame(1, $this->handleEveryRowOfQueue($driveDoctrineTransport), 'exactly one runs, the other is REPLAYED');
        // after: F put into the work queue once more
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport), 'a copy of a completed uuid is REPLAYED');
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
    }

    public function testARetryWhoseCommitAnswerWasLostLeavesTwoCopiesOfWhichExactlyOneRuns(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(32)));
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $savedFailedRow = $this->fetchRow($failedRowId);
        $this->assertSame(Command::FAILURE, (new CommandTester(new InterruptedDriveQueueRetryFailed(InterruptedDriveQueueRetryFailed::INTERRUPT_AFTER_COMMIT)))->execute(['--all' => true]));
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'the move committed');
        $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        // the operator (or a writer of the table) puts the saved row back and retries again
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $this->assertSame(2, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->assertSame(1, $this->handleEveryRowOfQueue($driveDoctrineTransport), 'exactly one copy runs');
    }

    public function testARetryInterruptedBetweenItsAuthorizationAndItsMoveLeavesTheRowRetryable(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(33)));
        $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $this->assertSame(Command::FAILURE, (new CommandTester(new InterruptedDriveQueueRetryFailed(InterruptedDriveQueueRetryFailed::INTERRUPT_BEFORE_MOVE)))->execute(['--all' => true]));
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'nothing lost: still in drive_failed');
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]), 'still authorized');
        $this->assertSame(1, $this->handleEveryRowOfQueue($driveDoctrineTransport));
    }

    public function testTheAgeExemptionHoldsOnlyForTheUuidOfARecordedFailure(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(34)));
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $savedFailedRow = $this->fetchRow($failedRowId);
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(35)));
        $otherRowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]);
        Config::overrideSettingForTest('CloudDrive.Server.settings.queue.maxMessageAgeSeconds', 1);
        sleep(2);
        $driveDoctrineTransport = $this->createTransport();
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $handledEnvelopes = [];
        for ($attempt = 0; $attempt < 10 && $this->countRowsOfQueue(self::QUEUE_NAME) > 0; $attempt++) {
            foreach ($this->receiveAll($driveDoctrineTransport) as $envelope) {
                $handledEnvelopes[] = $envelope->getMessage()->driveFileVersionId;
                $driveDoctrineTransport->ack($envelope);
            }
        }
        $this->assertSame([34], $handledEnvelopes, 'the failed job runs despite its age; job 35 of the same age does not');
        $this->assertRefusedRaw($otherRowId, DriveQueueRowRefusedException::REASON_REPLAYED, null);
        // used up at the ack: the saved failed row is now refused (ledger, and too old)
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport));
    }

    public function testACompletedRetryLeavesNoAuthorizationForACopyInTheFailedQueue(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(30)));
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $failedRow = $this->fetchRow($failedRowId);
        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--all' => true]));
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        // the saved failed row put back into drive_failed: its uuid completed
        $this->insertRow($failedRow['body'], json_decode($failedRow['headers'], true), DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $commandTester->execute(['--all' => true]);
        $this->assertStringContainsString('0 put back into their queue, 1 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
    }

    public function testARepeatedWorkerDeathIsRetriedOnlyByIdAndForgetsItsDeaths(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(27)));
        for ($deathIndex = 0; $deathIndex < 3; $deathIndex++) {
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $this->getDriveControlStoreService()->recordDeathOfLease($envelope->last(DriveQueueReceiptStamp::class)->leaseId);
            $this->simulateWorkerCrash();
        }
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $failedRowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE queue_name = ?', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $this->assertRefusedRaw($failedRowId, DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH, null);

        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $commandTester->execute(['--all' => true]);
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), '--all leaves a poison job');
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--id' => [$failedRowId]]));
        $retriedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(27, $retriedEnvelope->getMessage()->driveFileVersionId, 'its deaths were forgotten: handled again');
        $driveDoctrineTransport->ack($retriedEnvelope);
    }

    public function testAFailureGrantsNoAgeExemptionBeforeItsRetry(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(40)));
        $savedFailedRow = $this->fetchRow($this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport)));
        Config::overrideSettingForTest('CloudDrive.Server.settings.queue.maxMessageAgeSeconds', 1);
        sleep(2);
        $driveDoctrineTransport = $this->createTransport();
        // a writer of the queue table puts the saved failed row straight into the work queue: no retry, no exemption
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport), 'too old: refused');
        // the operator's retry opens the window: of the two rows of that uuid exactly one runs
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $this->assertSame(1, $this->handleEveryRowOfQueue($driveDoctrineTransport));
    }

    public function testTheAgeExemptionEndsWithItsWindowAndThePruneDeletesTheUnfinishedEntry(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(41)));
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $jobUuid = $receivedEnvelope->last(DriveMessageIdentityStamp::class)->uuid;
        $this->failReceivedJob($driveDoctrineTransport, $receivedEnvelope);
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $driveControlStoreService = $this->getDriveControlStoreService();
        $this->assertTrue($driveControlStoreService->hasAgeExemption($jobUuid, 60), 'retried just now');
        $this->getControlConnection()->executeStatement("UPDATE drive_control.failures SET retried_at = now() - interval '2 minutes' WHERE failed_uuid = ?", [$jobUuid]);
        $this->assertFalse($driveControlStoreService->hasAgeExemption($jobUuid, 60), 'the window from the retry is over');
        $driveControlStoreService->pruneOldRecords(86400, 60);
        $this->assertSame(0, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.failures WHERE failed_uuid = ?', [$jobUuid]), 'an unfinished entry goes after its window');
    }

    public function testTheDeathsOfAQuarantinedJobStayWhileItsFailureIsOpenAndADiscardWritesItsUuidIntoTheLedger(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(43)));
        for ($deathIndex = 0; $deathIndex < 3; $deathIndex++) {
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $this->getDriveControlStoreService()->recordDeathOfLease($envelope->last(DriveQueueReceiptStamp::class)->leaseId);
            $this->simulateWorkerCrash();
        }
        $identity = $envelope->last(DriveMessageIdentityStamp::class);
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $failedRowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE queue_name = ?', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $savedFailedRow = $this->fetchRow($failedRowId);
        $this->getControlConnection()->executeStatement("UPDATE drive_control.deaths SET last_death_at = now() - interval '30 days'");
        $this->getDriveControlStoreService()->pruneOldRecords(86400, 86400);
        $this->assertSame(3, $this->getDriveControlStoreService()->countDeaths(self::QUEUE_NAME, $identity->originUuid), 'kept while the quarantine is open');
        // a copy put back without --id still meets its count
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport));

        $commandTester = new CommandTester(new DriveQueueDiscardFailed());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--all' => true]));
        $this->assertStringContainsString('2 discarded (uuid in the ledger)', $commandTester->getDisplay());
        $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($identity->uuid), 'discarded: in the ledger');
        $this->assertNull($this->getDriveControlStoreService()->findRetryableFailure($identity->uuid, true), 'no retry left');
        $this->getDriveControlStoreService()->pruneOldRecords(86400, 86400);
        $this->assertSame(0, $this->getDriveControlStoreService()->countDeaths(self::QUEUE_NAME, $identity->originUuid), 'pruned once the failure is closed');
        // a copy of the discarded job is REPLAYED
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport));
    }

    /**
     * The reviewer's case: an authentic failed job with a large unsigned header is refused OVERSIZED by the decode, but
     * its signed part verifies: the discard writes its uuid into the ledger before the delete, so a stored copy without
     * the header is REPLAYED. A row whose identity cannot be authenticated is kept, never reported as discarded;
     * `--deleteUnverified` deletes it explicitly.
     */
    public function testADiscardOfAnOversizedAuthenticRowWritesItsUuidAndAnUnverifiedRowIsKept(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(61)));
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $jobUuid = $receivedEnvelope->last(DriveMessageIdentityStamp::class)->uuid;
        $failedRowId = $this->failReceivedJob($driveDoctrineTransport, $receivedEnvelope);
        $savedFailedRow = $this->fetchRow($failedRowId);
        $paddedHeaders = json_decode($savedFailedRow['headers'], true);
        $paddedHeaders['X-Padding'] = str_repeat('p', DriveQueueSerializer::DEFAULT_MAX_ROW_BYTES + 1024);
        $this->getDatabaseConnection()->executeStatement('UPDATE messenger_messages SET headers = ? WHERE id = ?', [json_encode($paddedHeaders), $failedRowId]);
        try {
            (new DriveQueueSerializer())->decode(['body' => $savedFailedRow['body'], 'headers' => $paddedHeaders]);
            $this->fail('the padded row must be refused');
        } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
            $this->assertSame(DriveQueueRowRefusedException::REASON_OVERSIZED, $driveQueueRowRefusedException->reasonCode);
        }
        $this->assertSame($jobUuid, (new DriveQueueSerializer())->authenticateIdentityOfRow(['body' => $savedFailedRow['body'], 'headers' => $paddedHeaders])?->uuid);

        $commandTester = new CommandTester(new DriveQueueDiscardFailed());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--id' => [$failedRowId]]), $commandTester->getDisplay());
        $this->assertStringContainsString('OVERSIZED, its signed part verifies: discarded', $commandTester->getDisplay());
        $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($jobUuid), 'DISCARDED in the ledger before the delete');
        // the stored copy without the extra header never runs
        $this->insertRow($savedFailedRow['body'], json_decode($savedFailedRow['headers'], true), self::QUEUE_NAME);
        $this->assertSame(0, $this->handleEveryRowOfQueue($driveDoctrineTransport));

        // a row whose MAC verifies under no key: kept and reported, the command exits 1
        $forgedHeaders = json_decode($savedFailedRow['headers'], true);
        $forgedHeaders[DriveQueueSerializer::SIGNATURE_HEADER] = 'v2:' . str_repeat('0', 64);
        $this->insertRow($savedFailedRow['body'], $forgedHeaders, DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $forgedRowId = (string)$this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE queue_name = ? ORDER BY id DESC LIMIT 1', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $commandTester = new CommandTester(new DriveQueueDiscardFailed());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--id' => [$forgedRowId]]));
        $this->assertStringContainsString('its identity cannot be authenticated: kept', $commandTester->getDisplay());
        $this->assertStringContainsString('0 discarded', $commandTester->getDisplay());
        $this->assertNotFalse($this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE id = ?', [$forgedRowId]), 'kept');
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--id' => [$forgedRowId], '--deleteUnverified' => true]));
        $this->assertStringContainsString('deleted without a ledger entry (--deleteUnverified)', $commandTester->getDisplay());
        $this->assertFalse($this->getDatabaseConnection()->fetchOne('SELECT id FROM messenger_messages WHERE id = ?', [$forgedRowId]));
    }

    /**
     * Lease fencing (docs/operations.md › Job queue › Lease fencing): two consumers of one row. The first stalls past
     * its deadline while a database writer resets `delivered_at`; while its supervisor still beats, nobody takes the
     * row over; once its heartbeat is stale the second consumer takes it over (the first lease DIED). The first
     * worker's late transaction, follow-up send, ack and reject are refused, its row and the ledger stay untouched;
     * the second one completes the job once.
     */
    public function testATakenOverLeaseFencesTheStaleWorkersWritesSendsAndAck(): void
    {
        $driveQueueConsumerService = $this->getDriveQueueConsumerService();
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(71)));
        $firstEnvelope = $this->receiveOne($driveDoctrineTransport);
        $firstLeaseId = $firstEnvelope->last(DriveQueueReceiptStamp::class)->leaseId;
        $jobUuid = $firstEnvelope->last(DriveMessageIdentityStamp::class)->uuid;
        $this->assertSame($firstLeaseId, $driveQueueConsumerService->getCurrentLeaseId());
        $driveQueueConsumerService->assertCurrentLeaseIsLive('a write of the live holder');

        // the first worker stalls past its deadline; a writer of the table hands the row out again
        $this->getControlConnection()->executeStatement("UPDATE drive_control.leases SET deadline = now() - interval '1 second' WHERE lease_id = ?", [$firstLeaseId]);
        $this->getDriveControlStoreService()->writeHeartbeat($driveQueueConsumerService->getConsumerId(), self::QUEUE_NAME, getmypid(), DriveQueueConsumerService::PHASE_HANDLE);
        $this->simulateWorkerCrash();
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'its supervisor still beats: it ends the child itself, no takeover');
        $this->assertNull($this->fetchLeaseOutcome($firstLeaseId));
        $this->getControlConnection()->executeStatement("UPDATE drive_control.heartbeats SET beat_at = now() - interval '10 minutes' WHERE consumer_id = ?", [$driveQueueConsumerService->getConsumerId()]);
        $this->simulateWorkerCrash();
        $secondEnvelope = $this->receiveOne($driveDoctrineTransport);
        $secondLeaseId = $secondEnvelope->last(DriveQueueReceiptStamp::class)->leaseId;
        $this->assertNotSame($firstLeaseId, $secondLeaseId);
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($firstLeaseId), 'taken over');

        // the first worker wakes up (its process still holds its own lease as the job in hand)
        $driveQueueConsumerService->setCurrentLeaseId($firstLeaseId);
        try {
            $driveQueueConsumerService->assertCurrentLeaseIsLive('a late write');
            $this->fail('a superseded lease must refuse its writes');
        } catch (DriveQueueLeaseLostException) {
        }
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        try {
            $driveTransactionsService->runInTransaction(fn (): int => $this->getDatabaseConnection()->executeStatement(
                "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('late', '{}', 'fence_probe', now(), now())"
            ));
            $this->fail('the late transaction must not commit');
        } catch (DriveQueueLeaseLostException) {
        }
        $this->assertSame(0, $this->countRowsOfQueue('fence_probe'), 'rolled back');
        try {
            $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(72)));
            $this->fail('a superseded job sends nothing');
        } catch (DriveQueueLeaseLostException) {
        }
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'no follow-up row');
        $this->assertNotNull((new DriveQueueWorkerSubscriber())->findLostLeaseRefusal($firstEnvelope), 'the consumer ends before retry and ack');
        foreach (['ack', 'reject'] as $settleMethodName) {
            try {
                $driveDoctrineTransport->{$settleMethodName}($firstEnvelope);
                $this->fail('the ' . $settleMethodName . ' of a superseded lease is refused');
            } catch (DriveQueueLeaseLostException) {
            }
            $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'the live holder\'s row stays');
            $this->assertFalse($this->getDriveControlStoreService()->isReplayed($jobUuid), 'no ledger entry from the stale worker');
        }
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($firstLeaseId), 'the stale lease is not rewritten');

        // the live holder completes the job once
        $driveQueueConsumerService->setCurrentLeaseId($secondLeaseId);
        $this->assertNull((new DriveQueueWorkerSubscriber())->findLostLeaseRefusal($secondEnvelope));
        $driveDoctrineTransport->ack($secondEnvelope);
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($jobUuid));
        $this->assertSame(DriveQueueLease::OUTCOME_ACKED, $this->fetchLeaseOutcome($secondLeaseId));
    }

    public function testAnExpiredLeaseOfTheSameRowIsReapedAsADeathWhileALiveOneLeavesTheRowUnhandled(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(42)));
        $firstEnvelope = $this->receiveOne($driveDoctrineTransport);
        $firstLeaseId = $firstEnvelope->last(DriveQueueReceiptStamp::class)->leaseId;
        $originUuid = $firstEnvelope->last(DriveMessageIdentityStamp::class)->originUuid;
        // the consumer's pod is gone; the row comes back while its lease is still within the deadline
        $this->simulateWorkerCrash();
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'held by a live lease: left unhandled');
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'never refused');
        $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertNull($this->fetchLeaseOutcome($firstLeaseId), 'the holder stays open');
        // past its deadline (no reaper ran: the new pod has another consumer id)
        $this->getControlConnection()->executeStatement("UPDATE drive_control.leases SET deadline = now() - interval '1 second' WHERE lease_id = ?", [$firstLeaseId]);
        $this->simulateWorkerCrash();
        $secondEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($firstLeaseId), 'reaped on the spot');
        $this->assertSame(1, $this->getDriveControlStoreService()->countDeaths(self::QUEUE_NAME, $originUuid));
        $driveDoctrineTransport->ack($secondEnvelope);
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
    }

    public function testAFailureThatCannotBeRecordedMovesNothing(): void
    {
        // the handler's failure send: throws, nothing written to drive_failed
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(44)));
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.failures RENAME TO failures_away');
        try {
            try {
                $this->failReceivedJob($driveDoctrineTransport, $receivedEnvelope);
                $this->fail('the failure send must throw');
            } catch (Throwable) {
            }
            $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
            $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'the original stays');
        } finally {
            $this->getDriveControlStoreService()->resetConnection();
            $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.failures_away RENAME TO failures');
            $this->getDriveControlStoreService()->forgetAvailability();
        }
        $this->getDatabaseConnection()->executeStatement('DELETE FROM messenger_messages');
        // a quarantine whose failure cannot be recorded: the row is released, not moved
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(47)));
        for ($deathIndex = 0; $deathIndex < 3; $deathIndex++) {
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $this->getDriveControlStoreService()->recordDeathOfLease($envelope->last(DriveQueueReceiptStamp::class)->leaseId);
            $this->simulateWorkerCrash();
        }
        $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.failures RENAME TO failures_away');
        try {
            $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
            $this->assertSame(0, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'not moved without its entry');
            $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME));
        } finally {
            $this->getDriveControlStoreService()->resetConnection();
            $this->getControlConnection()->executeStatement('ALTER TABLE drive_control.failures_away RENAME TO failures');
            $this->getDriveControlStoreService()->forgetAvailability();
        }
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'with its entry it is quarantined');
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertSame(1, (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.failures'));
    }

    public function testTheFailedQueueHandsOutNoJob(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(45)));
        $this->failReceivedJob($driveDoctrineTransport, $this->receiveOne($driveDoctrineTransport));
        $this->assertSame([], $this->receiveAll($this->createTransport(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME)));
        $this->assertSame(0, (int)$this->getDatabaseConnection()->fetchOne('SELECT count(*) FROM messenger_messages WHERE delivered_at IS NOT NULL'), 'not even fetched');
    }

    public function testTheRealWorkerAcknowledgesASymfonyRetrySoTheRetriedUuidIsInTheLedger(): void
    {
        $driveDoctrineTransport = $this->createTransport();
        $failedTransport = $this->createTransport(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $isHandlerFailing = true;
        $handledVersionIds = [];
        $messageBus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DriveOfficeRenditionMessage::class => [static function (DriveOfficeRenditionMessage $driveOfficeRenditionMessage) use (&$isHandlerFailing, &$handledVersionIds): void {
                if ($isHandlerFailing) {
                    throw new RuntimeException('the handler fails');
                }
                $handledVersionIds[] = $driveOfficeRenditionMessage->driveFileVersionId;
            }],
        ]))]);
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator([self::QUEUE_NAME => static fn () => $driveDoctrineTransport]),
            new ServiceLocator([self::QUEUE_NAME => static fn () => new MultiplierRetryStrategy(1, 0)])
        ));
        $eventDispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator([self::QUEUE_NAME => static fn () => $failedTransport])));
        $runWorkerForOneMessage = function () use ($driveDoctrineTransport, $messageBus, $eventDispatcher): void {
            $stopOnMessageLimitListener = new StopWorkerOnMessageLimitListener(1);
            $stopOnTimeLimitListener = new StopWorkerOnTimeLimitListener(10);
            $eventDispatcher->addSubscriber($stopOnMessageLimitListener);
            $eventDispatcher->addSubscriber($stopOnTimeLimitListener);
            (new Worker([self::QUEUE_NAME => $driveDoctrineTransport], $messageBus, $eventDispatcher))->run(['sleep' => 100000]);
            $eventDispatcher->removeSubscriber($stopOnMessageLimitListener);
            $eventDispatcher->removeSubscriber($stopOnTimeLimitListener);
        };
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(46)));
        $firstUuid = $this->decodeRow($this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages'))->last(DriveMessageIdentityStamp::class)->uuid;

        // the first failure: Symfony retries (a new row) and the worker acknowledges the first delivery
        $runWorkerForOneMessage();
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($firstUuid), 'the retried uuid is in the ledger');
        $retryRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]);
        $retryUuid = $this->decodeRow($retryRow)->last(DriveMessageIdentityStamp::class)->uuid;
        $this->assertNotSame($firstUuid, $retryUuid);
        // the second failure: retries spent, to drive_failed with that uuid, rejected without a ledger entry
        $runWorkerForOneMessage();
        $failedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $this->assertSame($retryUuid, $this->decodeRow($failedRow)->last(DriveMessageIdentityStamp::class)->uuid);
        $this->assertFalse($this->getDriveControlStoreService()->isReplayed($retryUuid));
        // fixed: the retry runs it once
        $isHandlerFailing = false;
        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--all' => true]));
        $runWorkerForOneMessage();
        $this->assertSame([46], $handledVersionIds);
        $this->assertTrue($this->getDriveControlStoreService()->isReplayed($retryUuid));
        $this->assertSame(0, (int)$this->getDatabaseConnection()->fetchOne('SELECT count(*) FROM messenger_messages'));
    }

    public function testTheControlConnectionLeavesNoSessionStateForTheApplicationsConnectionsOfThePool(): void
    {
        // run through PgBouncer in transaction mode (port 5437) this is the regression of a session SET on the control
        // connection reaching the application's connections of the same pool
        $driveControlStoreService = $this->getDriveControlStoreService();
        $driveControlStoreService->resetConnection();
        $databaseConnection = $this->getDatabaseConnection();
        $applicationSearchPath = (string)$databaseConnection->fetchOne('SHOW search_path');
        $applicationStatementTimeout = (string)$databaseConnection->fetchOne('SHOW statement_timeout');
        for ($operationIndex = 0; $operationIndex < 20; $operationIndex++) {
            $driveQueueLease = $driveControlStoreService->claimLease('pooler-test', self::QUEUE_NAME, 10);
            $messageUuid = DriveMessageIdentityStamp::generateUuid();
            $driveControlStoreService->attachMessageToLease($driveQueueLease, (string)$operationIndex, $messageUuid, $messageUuid, 60);
            $driveControlStoreService->closeLease($driveQueueLease->leaseId, DriveQueueLease::OUTCOME_ACKED, $messageUuid);
            $this->assertTrue($driveControlStoreService->isReplayed($messageUuid));
            $this->assertSame('pg_catalog, pg_temp', $driveControlStoreService->getConnection()->fetchOne('SHOW search_path'), 'the control SQL runs on the trusted path');
            // the application's connection still finds its unqualified tables and keeps its own timeout
            $this->assertSame(0, (int)$databaseConnection->fetchOne('SELECT count(*) FROM messenger_messages'));
            $this->assertSame($applicationSearchPath, (string)$databaseConnection->fetchOne('SHOW search_path'));
            $this->assertSame($applicationStatementTimeout, (string)$databaseConnection->fetchOne('SHOW statement_timeout'));
        }
        // the control connection's own session, read past its wrapper, has no setting of the control store either
        $nativeConnection = $driveControlStoreService->getConnection()->getNativeConnection();
        $this->assertSame($applicationSearchPath, (string)$nativeConnection->query('SHOW search_path')->fetchColumn());
        $this->assertSame($applicationStatementTimeout, (string)$nativeConnection->query('SHOW statement_timeout')->fetchColumn());
    }

    public function testACopyCheckedWhileTheOriginalIsHandledCannotAttachAfterItsCompletion(): void
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $messageUuid = DriveMessageIdentityStamp::generateUuid();
        $originalLease = $driveControlStoreService->claimLease('consumer-a', self::QUEUE_NAME, 10);
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ATTACHED, $driveControlStoreService->attachMessageToLease($originalLease, '1', $messageUuid, $messageUuid, 60));
        // consumer B fetched a copy and passed its ledger check while A was still handling the original ...
        $copyLease = $driveControlStoreService->claimLease('consumer-b', self::QUEUE_NAME, 10);
        $this->assertFalse($driveControlStoreService->isReplayed($messageUuid));
        // ... then A completes ...
        $driveControlStoreService->closeLease($originalLease->leaseId, DriveQueueLease::OUTCOME_ACKED, $messageUuid);
        // ... and B's attach sees the completion: the copy is never handled
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_REPLAYED, $driveControlStoreService->attachMessageToLease($copyLease, '2', $messageUuid, $messageUuid, 60));
    }

    protected function createTransport(string $queueName = self::QUEUE_NAME): DriveDoctrineTransport
    {
        /** @var DriveDoctrineTransport $driveDoctrineTransport */
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport(
            'drive-doctrine://default?queue_name=' . $queueName,
            ['transport_name' => $queueName],
            new DriveQueueSerializer()
        );
        return $driveDoctrineTransport;
    }

    protected function assertRefusedRaw(string $rowId, string $reasonCode, ?string $expectedBody): void
    {
        $row = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers, queue_name FROM messenger_messages WHERE id = ?', [$rowId]);
        $this->assertNotFalse($row, 'the refused row is kept');
        $this->assertSame(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, $row['queue_name']);
        $this->assertSame($reasonCode, json_decode($row['headers'], true)[DriveDoctrineConnection::REFUSAL_HEADER] ?? null);
        if ($expectedBody !== null) {
            $this->assertSame($expectedBody, $row['body'], 'moved raw: the body is untouched');
        }
    }

    protected function copyOnlyRowOfQueue(string $queueName): string
    {
        return (string)$this->getDatabaseConnection()->fetchOne(
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)
             SELECT body, headers, queue_name, created_at, available_at FROM messenger_messages WHERE queue_name = ? RETURNING id",
            [$queueName]
        );
    }

    /**
     * @param array<string, string> $headers
     */
    protected function insertRow(string $body, array $headers, string $queueName): void
    {
        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES (?, ?, ?, now(), now() - interval '1 minute')",
            [$body, json_encode($headers), $queueName]
        );
    }

    protected function receiveOne(DriveDoctrineTransport $driveDoctrineTransport): Envelope
    {
        $envelopes = $this->receiveAll($driveDoctrineTransport);
        $this->assertCount(1, $envelopes);
        return $envelopes[0];
    }

    /** @return Envelope[] */
    protected function receiveAll(DriveDoctrineTransport $driveDoctrineTransport): array
    {
        $envelopes = [];
        foreach ($driveDoctrineTransport->get() as $envelope) {
            $envelopes[] = $envelope;
        }
        return $envelopes;
    }

    protected function simulateWorkerCrash(): void
    {
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET delivered_at = TIMESTAMP '2000-01-01 00:00:00' WHERE delivered_at IS NOT NULL");
    }

    protected function fetchLeaseOutcome(string $leaseId): ?string
    {
        $outcome = $this->getControlConnection()->fetchOne('SELECT outcome FROM drive_control.leases WHERE lease_id = ?', [$leaseId]);
        return $outcome === false ? null : $outcome;
    }

    /**
     * Fails a received job as Symfony's failure listener does (sent to the failure transport, then rejected); the id
     * of its row in drive_failed
     */
    protected function failReceivedJob(DriveDoctrineTransport $driveDoctrineTransport, Envelope $receivedEnvelope): string
    {
        $failedEnvelope = $this->createTransport(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME)->send(
            $receivedEnvelope->with(new SentToFailureTransportStamp(self::QUEUE_NAME), new DelayStamp(0), new RedeliveryStamp(0))
        );
        $driveDoctrineTransport->reject($receivedEnvelope);
        return (string)$failedEnvelope->last(TransportMessageIdStamp::class)->getId();
    }

    /** Fetches until the queue is empty, acknowledging every job handed out; how many were handed out */
    protected function handleEveryRowOfQueue(DriveDoctrineTransport $driveDoctrineTransport): int
    {
        $handledCount = 0;
        for ($attempt = 0; $attempt < 10 && $this->countRowsOfQueue(self::QUEUE_NAME) > 0; $attempt++) {
            foreach ($this->receiveAll($driveDoctrineTransport) as $envelope) {
                $handledCount++;
                $driveDoctrineTransport->ack($envelope);
            }
        }
        return $handledCount;
    }

    /** @return array<string, mixed> */
    protected function fetchRow(string $rowId): array
    {
        return $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE id = ?', [$rowId]);
    }

    /** @param array<string, mixed> $row */
    protected function decodeRow(array $row): Envelope
    {
        return (new DriveQueueSerializer())->decode(['body' => $row['body'], 'headers' => json_decode($row['headers'], true)]);
    }

    protected function countRowsOfQueue(string $queueName): int
    {
        return (int)$this->getDatabaseConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queueName]);
    }

    protected function setSecrets(string $secrets): void
    {
        $_SERVER['CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS'] = $_ENV['CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS'] = $secrets;
        putenv('CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS=' . $secrets);
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        return ServerTestDatabaseSchema::getDriveControlStoreService();
    }

    /** @return array<string, int> the rows of every table of the control store */
    protected function countControlStoreRows(): array
    {
        $rowCounts = [];
        foreach (DriveControlStoreService::TABLE_NAMES as $tableName) {
            $rowCounts[$tableName] = (int)$this->getControlConnection()->fetchOne('SELECT count(*) FROM drive_control.' . $tableName);
        }
        return $rowCounts;
    }

    /** The next transaction id the server would assign: it moves with every transaction that writes, on any connection */
    protected function fetchWriteTransactionHorizon(): string
    {
        return (string)$this->getControlConnection()->fetchOne('SELECT pg_catalog.pg_snapshot_xmax(pg_catalog.pg_current_snapshot())');
    }

    protected function fetchDeliveryCountHeader(): ?string
    {
        $headers = json_decode((string)$this->getDatabaseConnection()->fetchOne('SELECT headers FROM messenger_messages'), true);
        return $headers[DriveDoctrineConnection::DELIVERY_COUNT_HEADER] ?? null;
    }

    protected function getDriveQueueConsumerService(): DriveQueueConsumerService
    {
        /** @var DriveQueueConsumerService $driveQueueConsumerService */
        $driveQueueConsumerService = DDDService::instance()->getService(DriveQueueConsumerService::class);
        return $driveQueueConsumerService;
    }

    protected function getControlConnection(): DatabaseConnection
    {
        return $this->getDriveControlStoreService()->getConnection();
    }

    protected function getDatabaseConnection(): DatabaseConnection
    {
        return EntityManagerFactory::getInstance()->getConnection();
    }

    public function testTheDeliveredIndexIsBuiltConcurrentlyAndAnInvalidOneIsRebuilt(): void
    {
        // review finding: the index was built blocking inside the apply; a failed CONCURRENTLY build leaves an invalid one
        $connection = $this->getDatabaseConnection();
        $lockTimeoutBefore = (string)$connection->fetchOne('SHOW lock_timeout');
        $this->assertStringContainsString('CREATE INDEX CONCURRENTLY', DriveDoctrineConnection::buildDeliveredIndexStatement(DriveDoctrineTransportFactory::TABLE_NAME));
        DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME);
        $connection->executeStatement('UPDATE pg_catalog.pg_index SET indisvalid = false WHERE indexrelid = pg_catalog.to_regclass(?)', [DriveDoctrineConnection::DELIVERED_INDEX_NAME]);
        DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME);
        $this->assertTrue((bool)$connection->fetchOne('SELECT indisvalid FROM pg_catalog.pg_index WHERE indexrelid = pg_catalog.to_regclass(?)', [DriveDoctrineConnection::DELIVERED_INDEX_NAME]), 'rebuilt valid');
        // an older open transaction keeps a concurrent build waiting: bounded, nothing invalid stays behind
        $connection->executeStatement('DROP INDEX IF EXISTS ' . DriveDoctrineConnection::DELIVERED_INDEX_NAME);
        // another failure is named as itself, not as the wait
        $this->assertStringContainsString('no_such_table', (string)DriveDoctrineConnection::ensureDeliveredIndex('no_such_table'));
        $otherConnection = \Doctrine\DBAL\DriverManager::getConnection($connection->getParams());
        $otherConnection->beginTransaction();
        $otherConnection->fetchOne('SELECT count(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);
        $startedAt = microtime(true);
        try {
            $this->assertSame('an open transaction kept its concurrent build waiting past 1 s', DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME, 1), 'not built while the transaction is open, said so');
        } finally {
            $otherConnection->rollBack();
            $otherConnection->close();
        }
        $this->assertLessThan(10, microtime(true) - $startedAt, 'the wait is bounded');
        $this->assertNull(DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME), 'built once the transaction ended (an unfinished one replaced)');
        $this->assertSame(1, (int)$connection->fetchOne('SELECT CASE WHEN indisvalid THEN 1 ELSE 0 END FROM pg_catalog.pg_index WHERE indexrelid = pg_catalog.to_regclass(?)', [DriveDoctrineConnection::DELIVERED_INDEX_NAME]));
        // the pooled connection's session is never touched (review finding: set_config on a pooled connection)
        $this->assertSame($lockTimeoutBefore, (string)$connection->fetchOne('SHOW lock_timeout'));
        // a direct host that cannot be reached is a warning, never an exception of the apply (review finding)
        $directPortEnvName = EntityManagerFactory::getEnvName(EntityManagerFactory::getActiveScope() ?? EntityManagerFactory::SCOPE_DEFAULT, 'DIRECT_PORT');
        $directPortBefore = getenv($directPortEnvName);
        $serverDirectPortBefore = $_SERVER[$directPortEnvName] ?? null;
        $envDirectPortBefore = $_ENV[$directPortEnvName] ?? null;
        $_SERVER[$directPortEnvName] = $_ENV[$directPortEnvName] = '1';
        putenv($directPortEnvName . '=1');
        try {
            $this->assertStringContainsString('the direct host cannot be asked', (string)DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME));
        } finally {
            if ($serverDirectPortBefore === null) {
                unset($_SERVER[$directPortEnvName]);
            } else {
                $_SERVER[$directPortEnvName] = $serverDirectPortBefore;
            }
            if ($envDirectPortBefore === null) {
                unset($_ENV[$directPortEnvName]);
            } else {
                $_ENV[$directPortEnvName] = $envDirectPortBefore;
            }
            putenv($directPortBefore === false ? $directPortEnvName : $directPortEnvName . '=' . $directPortBefore);
        }
    }

    public function testTheNextDueTimeIsReadFromOneIndexedRowAndNeverLate(): void
    {
        $connection = $this->getDatabaseConnection();
        DriveDoctrineConnection::ensureDeliveredIndex(DriveDoctrineTransportFactory::TABLE_NAME);
        $this->assertNull(DriveDoctrineConnection::findNextDueAtOfQueue($connection, DriveDoctrineTransportFactory::TABLE_NAME, self::QUEUE_NAME, 3600));
        $insert = "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at) VALUES ('x', '{}', ?, now(), ?, ?)";
        $connection->executeStatement($insert, [self::QUEUE_NAME, '2030-01-01 00:00:00', null]);
        $connection->executeStatement($insert, [self::QUEUE_NAME, '2020-01-01 00:00:00', '2029-01-01 00:00:00']);
        $connection->executeStatement($insert, ['drive_ingest', '2019-01-01 00:00:00', null]);
        // the delivered row is due an hour after its delivery: earlier than the waiting one
        $this->assertSame((int)(new \DateTimeImmutable('2029-01-01 01:00:00', new \DateTimeZone('UTC')))->getTimestamp(), DriveDoctrineConnection::findNextDueAtOfQueue($connection, DriveDoctrineTransportFactory::TABLE_NAME, self::QUEUE_NAME, 3600));
        $this->assertSame((int)(new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(), DriveDoctrineConnection::findNextDueAtOfQueue($connection, DriveDoctrineTransportFactory::TABLE_NAME, self::QUEUE_NAME, 86400 * 400));

        // never a scan of the queue: both lookups are index scans (the prober has a deadline)
        $connection->executeStatement('SET enable_seqscan = off');
        try {
            $plan = implode("\n", $connection->fetchFirstColumn(
                'EXPLAIN ' . DriveDoctrineConnection::buildNextDueAtQuery(DriveDoctrineTransportFactory::TABLE_NAME),
                [self::QUEUE_NAME, self::QUEUE_NAME, 3600]
            ));
        } finally {
            $connection->executeStatement('RESET enable_seqscan');
        }
        $this->assertStringNotContainsString('Seq Scan', $plan);
        $this->assertStringNotContainsString('Sort', $plan, 'each lookup reads the index in order and stops after one row');
        $this->assertStringContainsString(DriveDoctrineConnection::DELIVERED_INDEX_NAME, $plan);
    }
}

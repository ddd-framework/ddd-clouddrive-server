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
        $this->assertNull($driveControlStoreService->recordDeathOfLease($emptyLease->leaseId), 'no job, no death');
        $this->assertSame(DriveQueueLease::OUTCOME_ABANDONED, $this->fetchLeaseOutcome($emptyLease->leaseId));

        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(16)));
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $leaseId = (string)$envelope->last(DriveQueueReceiptStamp::class)?->leaseId;
        $this->getControlConnection()->executeStatement("UPDATE drive_control.leases SET deadline = now() - interval '10 minutes' WHERE lease_id = ?", [$leaseId]);
        $this->assertSame(1, $driveControlStoreService->reapAbandonedLeases(60, 30));
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($leaseId));
        $this->assertSame(1, $driveControlStoreService->countDeaths(self::QUEUE_NAME, $envelope->last(DriveMessageIdentityStamp::class)->originUuid));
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

    public function testTheRetryCommandSendsAFailedJobBackAsANewDeliveryAndNeverARefusedRow(): void
    {
        $failedEnvelope = new Envelope(new DriveOfficeRenditionMessage(25), [new SentToFailureTransportStamp(self::QUEUE_NAME), new RedeliveryStamp(3)]);
        $this->createTransport(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME)->send($failedEnvelope);
        $failedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT id, body, headers FROM messenger_messages WHERE queue_name = ?', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $failedIdentity = (new DriveQueueSerializer())->decode(['body' => $failedRow['body'], 'headers' => json_decode($failedRow['headers'], true)])->last(DriveMessageIdentityStamp::class);
        // a replayed copy refused into drive_failed
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(26)));
        $copiedRowId = $this->copyOnlyRowOfQueue(self::QUEUE_NAME);
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport));
        $this->assertRefusedRaw($copiedRowId, DriveQueueRowRefusedException::REASON_REPLAYED, null);

        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--id' => [$copiedRowId]]), 'a refused row is never retried');
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--all' => true]));
        $this->assertStringContainsString('1 retried as a new delivery, 1 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'the refused copy stays in drive_failed');

        $retriedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $retriedIdentity = $retriedEnvelope->last(DriveMessageIdentityStamp::class);
        $this->assertSame(25, $retriedEnvelope->getMessage()->driveFileVersionId);
        $this->assertNotSame($failedIdentity->uuid, $retriedIdentity->uuid, 'a new delivery');
        $this->assertSame($failedIdentity->originUuid, $retriedIdentity->originUuid, 'the same job: its deaths still count');
        $this->assertNull($retriedEnvelope->last(SentToFailureTransportStamp::class));
        $this->assertNotNull($retriedEnvelope->last(DriveQueueReceiptStamp::class)?->leaseId, 'handled under a lease');
        $driveDoctrineTransport->ack($retriedEnvelope);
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
        $this->assertStringContainsString('0 retried as a new delivery, 2 without a retry authorization', $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--id' => [$copiedRowId]]), 'named or not: no authorization, no retry');
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->assertSame(2, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'both stay in drive_failed');
    }

    public function testARetryAuthorizationIsConsumedOnceSoACopyOfARetriedRowStays(): void
    {
        $this->createTransport(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME)->send(new Envelope(new DriveOfficeRenditionMessage(30), [new SentToFailureTransportStamp(self::QUEUE_NAME)]));
        $failedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [DriveDoctrineTransportFactory::FAILED_QUEUE_NAME]);
        $commandTester = new CommandTester(new DriveQueueRetryFailed());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--all' => true]));
        $driveDoctrineTransport = $this->createTransport();
        $driveDoctrineTransport->ack($this->receiveOne($driveDoctrineTransport));
        // the saved failed row put back: its authorization is spent
        $this->insertRow($failedRow['body'], json_decode($failedRow['headers'], true), DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $commandTester->execute(['--all' => true]);
        $this->assertStringContainsString('0 retried as a new delivery, 1 without a retry authorization', $commandTester->getDisplay());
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

    public function testACopyCheckedWhileTheOriginalIsHandledCannotAttachAfterItsCompletion(): void
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $messageUuid = DriveMessageIdentityStamp::generateUuid();
        $originalLease = $driveControlStoreService->claimLease('consumer-a', self::QUEUE_NAME, 10);
        $this->assertTrue($driveControlStoreService->attachMessageToLease($originalLease, '1', $messageUuid, $messageUuid, 60));
        // consumer B fetched a copy and passed its ledger check while A was still handling the original ...
        $copyLease = $driveControlStoreService->claimLease('consumer-b', self::QUEUE_NAME, 10);
        $this->assertFalse($driveControlStoreService->isReplayed($messageUuid));
        // ... then A completes ...
        $driveControlStoreService->closeLease($originalLease->leaseId, DriveQueueLease::OUTCOME_ACKED, $messageUuid);
        // ... and B's attach sees the completion: the copy is never handled
        $this->assertFalse($driveControlStoreService->attachMessageToLease($copyLease, '2', $messageUuid, $messageUuid, 60));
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

    protected function getControlConnection(): DatabaseConnection
    {
        return $this->getDriveControlStoreService()->getConnection();
    }

    protected function getDatabaseConnection(): DatabaseConnection
    {
        return EntityManagerFactory::getInstance()->getConnection();
    }
}

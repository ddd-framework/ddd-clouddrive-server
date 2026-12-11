<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransport;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueReceiptStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueResign;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Doctrine\DBAL\Connection as DatabaseConnection;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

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
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'a 1.1.0 consumer never unserializes');
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));

        $commandTester = new CommandTester(new DriveQueueResign());
        $this->assertSame(0, $commandTester->execute([]));
        $this->assertStringContainsString('1 rows of 1.0.x converted', $commandTester->getDisplay());
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME), 'back in the queue of its message class');
        $envelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertInstanceOf(DriveOfficeRenditionMessage::class, $envelope->getMessage());
        $this->assertSame(12, $envelope->getMessage()->driveFileVersionId);
        $this->assertSame(1, $envelope->last(RedeliveryStamp::class)?->getRetryCount());

        $commandTester->execute([]);
        $this->assertStringContainsString('0 rows of 1.0.x converted', $commandTester->getDisplay());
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
            $this->assertSame(13, $this->receiveOne($this->createTransport())->getMessage()->driveFileVersionId, 'the old key may leave the list');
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

    public function testWithoutTheControlStoreTheQueueRunsAsBefore(): void
    {
        ServerTestDatabaseSchema::dropControlStore();
        try {
            $driveDoctrineTransport = $this->createTransport();
            $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(18)));
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $this->assertNull($envelope->last(DriveQueueReceiptStamp::class)?->leaseId, 'no lease without the store');
            $driveDoctrineTransport->ack($envelope);
            $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
        } finally {
            ServerTestDatabaseSchema::recreateControlStore();
        }
    }

    protected function createTransport(): DriveDoctrineTransport
    {
        /** @var DriveDoctrineTransport $driveDoctrineTransport */
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport(
            'drive-doctrine://default?queue_name=' . self::QUEUE_NAME,
            ['transport_name' => self::QUEUE_NAME],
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

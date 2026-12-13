<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDeliveryCountStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransport;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Modules\CloudDriveServer\Exceptions\DriveMessageDeliveryLimitExceededException;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Doctrine\DBAL\Connection as DatabaseConnection;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * A job whose handler takes the worker down (out of memory, a segfault) is never counted as a failed attempt by
 * Messenger and comes back after `redeliver_timeout` forever (docs/operations.md › Poison messages). Every fetch counts
 * the row's deliveries in its headers; a row delivered more than `maxDeliveries` times goes to `drive_failed`.
 * A crash is simulated by not acknowledging the row and moving its `delivered_at` behind the redeliver timeout.
 */
class PoisonMessageTest extends ServerApiTestCase
{
    protected const string QUEUE_NAME = 'drive_render';

    public function testEveryFetchCountsTheDelivery(): void
    {
        $driveDoctrineTransport = $this->createTransport(5);
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage()));
        for ($expectedDeliveryCount = 1; $expectedDeliveryCount <= 3; $expectedDeliveryCount++) {
            $envelope = $this->receiveOne($driveDoctrineTransport);
            $this->assertSame($expectedDeliveryCount, $envelope->last(DriveDeliveryCountStamp::class)?->deliveryCount);
            $this->simulateWorkerCrash();
        }
        $storedHeaders = json_decode((string)$this->getDatabaseConnection()->fetchOne('SELECT headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE_NAME]), true);
        $this->assertSame('3', $storedHeaders[DriveDoctrineConnection::DELIVERY_COUNT_HEADER], 'the count is persisted at fetch, before any handler runs');
    }

    public function testAfterMaxDeliveriesTheJobGoesToTheFailedQueue(): void
    {
        $driveDoctrineTransport = $this->createTransport(2);
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage()));
        $this->receiveOne($driveDoctrineTransport);
        $this->simulateWorkerCrash();
        $this->receiveOne($driveDoctrineTransport);
        $this->simulateWorkerCrash();
        $this->assertSame([], $this->receiveAll($driveDoctrineTransport), 'the third delivery is never handed to a worker');
        $this->assertSame(0, $this->countRowsOfQueue(self::QUEUE_NAME));
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));

        $failedTransport = DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=' . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $failedRow = $failedTransport->get();
        $this->assertNotNull($failedRow);
        $failedEnvelope = (new PhpSerializer())->decode(['body' => $failedRow['body'], 'headers' => $failedRow['headers']]);
        $this->assertSame(self::QUEUE_NAME, $failedEnvelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName(), 'messenger:failed:retry sends it back to its transport');
        $this->assertSame(DriveMessageDeliveryLimitExceededException::class, $failedEnvelope->last(ErrorDetailsStamp::class)?->getExceptionClass());
        $this->assertInstanceOf(stdClass::class, $failedEnvelope->getMessage());
    }

    public function testARowWrittenBeforeTheCounterCountsFromZero(): void
    {
        // a row of 1.0.2 or older: headers without the count, already delivered once and lost
        $messageBody = (new PhpSerializer())->encode(new Envelope($this->createProbeMessage()))['body'];
        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at) VALUES (?, '{\"type\":\"stdClass\"}', ?, TIMESTAMP '2000-01-01 00:00:00', TIMESTAMP '2000-01-01 00:00:00', TIMESTAMP '2000-01-01 00:00:00')",
            [$messageBody, self::QUEUE_NAME]
        );
        $envelope = $this->receiveOne($this->createTransport(5));
        $this->assertSame(1, $envelope->last(DriveDeliveryCountStamp::class)?->deliveryCount);
        $this->assertSame(0, DriveDoctrineConnection::findDeliveryCountInHeaders([]));
        $this->assertSame(0, DriveDoctrineConnection::findDeliveryCountInHeaders([DriveDoctrineConnection::DELIVERY_COUNT_HEADER => 'x']));
        $this->assertSame(4, DriveDoctrineConnection::findDeliveryCountInHeaders([DriveDoctrineConnection::DELIVERY_COUNT_HEADER => 4]));
    }

    public function testARetryAfterAnExceptionStartsItsOwnCount(): void
    {
        // Messenger's retry: the received envelope (stamps included) is sent again as a new row, the old row rejected
        $driveDoctrineTransport = $this->createTransport(2);
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage()));
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->simulateWorkerCrash();
        $receivedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(2, $receivedEnvelope->last(DriveDeliveryCountStamp::class)?->deliveryCount);
        $driveDoctrineTransport->send($receivedEnvelope->with(new RedeliveryStamp(1)));
        $driveDoctrineTransport->reject($receivedEnvelope);
        $retriedEnvelope = $this->receiveOne($driveDoctrineTransport);
        $this->assertSame(1, $retriedEnvelope->last(DriveDeliveryCountStamp::class)?->deliveryCount, 'the count is no stamp: a retry never inherits it');
        $this->assertSame(1, $this->countRowsOfQueue(self::QUEUE_NAME));
    }

    public function testTheFailedQueueIsNeverMovedOnItsOwn(): void
    {
        $failedQueueTransport = $this->createTransport(1, DriveDoctrineTransportFactory::FAILED_QUEUE_NAME);
        $failedQueueTransport->send(new Envelope($this->createProbeMessage()));
        for ($fetchIndex = 0; $fetchIndex < 3; $fetchIndex++) {
            $this->assertSame([], $this->receiveAll($failedQueueTransport), 'the failed queue is never consumed');
        }
        $this->assertSame(1, $this->countRowsOfQueue(DriveDoctrineTransportFactory::FAILED_QUEUE_NAME), 'nor moved: the row stays');
    }

    public function testARowDeliveredBeforeGoesBehindTheRowsNeverDeliveredUntilItIsOverdue(): void
    {
        $driveDoctrineTransport = $this->createTransport(5);
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage('died-once')));
        $this->receiveOne($driveDoctrineTransport);
        // its consumer died: due again just past the redeliver timeout (3600 s), not yet overdue
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET delivered_at = pg_catalog.now() - interval '3700 seconds' WHERE delivered_at IS NOT NULL");
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage('fresh')));
        $this->assertSame('fresh', $this->receiveOne($driveDoctrineTransport)->getMessage()->probe, 'a job that took a consumer down is not the first thing run again');
        $this->assertSame('died-once', $this->receiveOne($driveDoctrineTransport)->getMessage()->probe, 'then it runs');

        // overdue by REDELIVERY_DEFERRAL_SECONDS: first again, never starved by a backlog
        $this->getDatabaseConnection()->executeStatement('DELETE FROM messenger_messages');
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage('died-long-ago')));
        $this->receiveOne($driveDoctrineTransport);
        $this->simulateWorkerCrash();
        $driveDoctrineTransport->send(new Envelope($this->createProbeMessage('fresh')));
        $this->assertSame('died-long-ago', $this->receiveOne($driveDoctrineTransport)->getMessage()->probe);
    }

    public function testTheFactoryReadsTheSetting(): void
    {
        $this->assertSame(5, DriveDoctrineTransportFactory::findMaxDeliveries());
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport(
            'drive-doctrine://default?queue_name=' . self::QUEUE_NAME,
            ['transport_name' => self::QUEUE_NAME],
            new PhpSerializer()
        );
        $this->assertInstanceOf(DriveDoctrineTransport::class, $driveDoctrineTransport);
        $this->assertSame(5, $driveDoctrineTransport->getMaxDeliveries());
    }

    protected function createTransport(int $maxDeliveries, string $queueName = self::QUEUE_NAME): DriveDoctrineTransport
    {
        return new DriveDoctrineTransport(
            DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=' . $queueName),
            new PhpSerializer(),
            $maxDeliveries,
            DriveDoctrineTransportFactory::FAILED_QUEUE_NAME,
            $queueName
        );
    }

    protected function createProbeMessage(string $probe = 'poison'): stdClass
    {
        $probeMessage = new stdClass();
        $probeMessage->probe = $probe;
        return $probeMessage;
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

    /** The worker died while handling: no ack, and the redeliver timeout (3600 s) has long passed */
    protected function simulateWorkerCrash(): void
    {
        $this->getDatabaseConnection()->executeStatement("UPDATE messenger_messages SET delivered_at = TIMESTAMP '2000-01-01 00:00:00' WHERE delivered_at IS NOT NULL");
    }

    protected function countRowsOfQueue(string $queueName): int
    {
        return (int)$this->getDatabaseConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queueName]);
    }

    protected function getDatabaseConnection(): DatabaseConnection
    {
        return EntityManagerFactory::getInstance()->getConnection();
    }
}

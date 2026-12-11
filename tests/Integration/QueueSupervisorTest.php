<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueReceiptStamp;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Messenger\Exceptions\WorkerStateResetFailedException;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Tests\CloudDriveServer\Support\AppConsoleDriveQueueSupervise;
use DDD\Tests\CloudDriveServer\Support\RecordingDriveQueueWorkerSubscriber;
use DDD\Tests\CloudDriveServer\Support\ScriptedChildDriveQueueSupervise;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * The supervisor's deadlines and the consumer's leave checks (D2; docs/operations.md › Job queue): a child past its
 * HANDLE deadline is killed and its lease stays open for the death count, a kill in ACK closes the lease ACK_KILLED,
 * the scratch directory is emptied, heartbeats are written; a handler that left a transaction or after-commit work
 * open, a drive message without the transport's receipt and a failed fail-closed reset end the consumer before the ack.
 */
class QueueSupervisorTest extends ServerApiTestCase
{
    protected const string QUEUE_NAME = 'drive_render';

    protected string $scratchRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratchRoot = sys_get_temp_dir() . '/drive-supervisor-test-' . getmypid();
    }

    protected function tearDown(): void
    {
        DriveQueueConsumerService::emptyDirectory($this->scratchRoot);
        @rmdir($this->scratchRoot);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testAHandlerPastItsDeadlineIsKilledAndItsLeaseStaysForTheDeathCount(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '1', '11111111-1111-4111-8111-111111111111', '11111111-1111-4111-8111-111111111111', 1);
        $startedAt = microtime(true);
        $this->runSupervisor([DriveQueuePhaseReport::create('HANDLE', self::QUEUE_NAME, $driveQueueLease->leaseId, time() + 1)->toLine()]);
        $this->assertLessThan(15, microtime(true) - $startedAt, 'killed at the deadline, not after the child\'s 30 s');
        $killRow = $driveControlStoreService->getConnection()->fetchAssociative('SELECT phase, lease_id FROM drive_control.kills');
        $this->assertSame('HANDLE', $killRow['phase']);
        $this->assertSame($driveQueueLease->leaseId, $killRow['lease_id']);
        $this->assertSame(1, $driveControlStoreService->findLiveLeasesOfConsumer('test-host:drive_render')->count(), 'the next child records the death');
        $this->assertSame([], array_values(array_diff(scandir($this->scratchRoot . '/test-host_drive_render') ?: [], ['.', '..'])), 'the scratch directory is emptied');
        $this->assertSame(1, $driveControlStoreService->countLiveConsumers(self::QUEUE_NAME, 60), 'the supervisor wrote a heartbeat');

        putenv(DriveQueueConsumerService::CONSUMER_ID_ENV . '=test-host:drive_render');
        try {
            $driveQueueConsumerService = new DriveQueueConsumerService();
            $driveQueueConsumerService->recordPredecessorDeathsOnce($driveControlStoreService);
        } finally {
            putenv(DriveQueueConsumerService::CONSUMER_ID_ENV);
        }
        $this->assertSame(1, $driveControlStoreService->countDeaths(self::QUEUE_NAME, '11111111-1111-4111-8111-111111111111'));
    }

    public function testAStalledControlStoreNeverHoldsTheDeadline(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([DriveQueuePhaseReport::create('HANDLE', self::QUEUE_NAME, $driveQueueLease->leaseId, time() + 1)->toLine()]);
        // the control agent never reads a record: as a control store connection whose backend stopped answering
        $scriptedChildDriveQueueSupervise->isControlAgentStalled = true;
        $startedAt = microtime(true);
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $elapsedSeconds = microtime(true) - $startedAt;
        $this->assertLessThan(10 + AppConsoleDriveQueueSupervise::CONTROL_AGENT_DRAIN_SECONDS, $elapsedSeconds, 'the child was killed at its deadline, not after its 30 s');
        $this->assertSame(0, (int)$driveControlStoreService->getConnection()->fetchOne('SELECT count(*) FROM drive_control.kills'), 'the kill record was the agent\'s, which never wrote');
    }

    public function testAKillInTheAckPhaseIsNoDeath(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '2', '22222222-2222-4222-8222-222222222222', '22222222-2222-4222-8222-222222222222', 1);
        $this->runSupervisor([DriveQueuePhaseReport::create('ACK', self::QUEUE_NAME, $driveQueueLease->leaseId, time() + 1)->toLine()]);
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $driveControlStoreService->getConnection()->fetchOne('SELECT outcome FROM drive_control.leases WHERE lease_id = ?', [$driveQueueLease->leaseId]));
        $this->assertSame(0, $driveControlStoreService->recordDeathsOfLiveLeasesOfConsumer('test-host:drive_render'));
    }

    public function testAChildThatEndsCleanlyIsNotKilled(): void
    {
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([]);
        $scriptedChildDriveQueueSupervise->childSleepSeconds = 0;
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertSame(0, (int)ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->fetchOne('SELECT count(*) FROM drive_control.kills'));
    }

    public function testASupervisedMessengerConsumerHandlesAJobUnderItsConsumerIdAndLease(): void
    {
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=' . self::QUEUE_NAME, [], new DriveQueueSerializer());
        $driveDoctrineTransport->send(new Envelope(new DriveOfficeRenditionMessage(987654)));
        $commandTester = new CommandTester(new AppConsoleDriveQueueSupervise());
        $commandTester->execute(['transport' => self::QUEUE_NAME, '--consumerId' => 'test-host:drive_render', '--scratchRoot' => $this->scratchRoot, '--maxRestarts' => '1', '--limit' => '1', '--timeLimit' => '30']);
        $controlConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $this->assertSame(0, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM messenger_messages'), 'handled and acknowledged');
        $this->assertSame(
            [['consumer_id' => 'test-host:drive_render', 'outcome' => DriveQueueLease::OUTCOME_ACKED]],
            $controlConnection->fetchAllAssociative("SELECT consumer_id, outcome FROM drive_control.leases WHERE message_uuid IS NOT NULL")
        );
        $this->assertSame(0, (int)$controlConnection->fetchOne('SELECT count(*) FROM drive_control.kills'));
    }

    public function testTheConsumerEndsBeforeTheAckWhenAHandlerLeftATransactionOpen(): void
    {
        $envelope = $this->createReceivedEnvelope();
        $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
        $recordingDriveQueueWorkerSubscriber->onMessageHandledCheckLeave(new WorkerMessageHandledEvent($envelope, self::QUEUE_NAME));
        $this->assertNull($recordingDriveQueueWorkerSubscriber->recordedExitCode, 'a clean handler leaves');

        EntityManagerFactory::getInstance()->getConnection()->beginTransaction();
        $recordingDriveQueueWorkerSubscriber->onMessageHandledCheckLeave(new WorkerMessageHandledEvent($envelope, self::QUEUE_NAME));
        $this->assertSame(70, $recordingDriveQueueWorkerSubscriber->recordedExitCode);
        EntityManagerFactory::getInstance()->getConnection()->rollBack();
    }

    public function testTheConsumerEndsBeforeTheAckWhenWorkIsLeftForAfterACommit(): void
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        // queued inside a transaction whose commit never ran the work (a handler that committed around the service)
        EntityManagerFactory::getInstance()->getConnection()->beginTransaction();
        $driveAfterCommitService->runAfterCommit(static function (): void {
        });
        EntityManagerFactory::getInstance()->getConnection()->commit();
        try {
            $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
            $recordingDriveQueueWorkerSubscriber->onMessageFailedCheckLeave(new WorkerMessageFailedEvent($this->createReceivedEnvelope(), self::QUEUE_NAME, new RuntimeException('x')));
            $this->assertSame(70, $recordingDriveQueueWorkerSubscriber->recordedExitCode);
        } finally {
            $driveAfterCommitService->discardPending();
        }
    }

    public function testAFailedFailClosedResetAndAMissingReceiptEndTheConsumer(): void
    {
        $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
        $recordingDriveQueueWorkerSubscriber->onMessageFailedCheckLeave(new WorkerMessageFailedEvent(
            $this->createReceivedEnvelope(),
            self::QUEUE_NAME,
            new RuntimeException('handler', 0, new WorkerStateResetFailedException('reset'))
        ));
        $this->assertSame(70, $recordingDriveQueueWorkerSubscriber->recordedExitCode);

        $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
        $recordingDriveQueueWorkerSubscriber->onMessageReceived(new WorkerMessageReceivedEvent(new Envelope(new DriveOfficeRenditionMessage(1)), 'sync'));
        $this->assertSame(70, $recordingDriveQueueWorkerSubscriber->recordedExitCode, 'a drive message that did not come through the drive transport');
    }

    public function testTheScratchDirectoryIsEmptiedAfterEveryJobAndAtTheStart(): void
    {
        $scratchDirectory = $this->scratchRoot . '/scratch-test';
        @mkdir($scratchDirectory . '/nested', 0700, true);
        file_put_contents($scratchDirectory . '/left-by-a-job', 'x');
        file_put_contents($scratchDirectory . '/nested/deeper', 'x');
        $previousScratchDirectory = getenv(DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV);
        putenv(DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV . '=' . $scratchDirectory);
        try {
            $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
            $worker = new Worker([], $this->createMock(MessageBusInterface::class));
            $recordingDriveQueueWorkerSubscriber->onWorkerRunning(new WorkerRunningEvent($worker, true));
            $this->assertFileExists($scratchDirectory . '/left-by-a-job', 'an idle round empties nothing');

            $recordingDriveQueueWorkerSubscriber->onWorkerRunning(new WorkerRunningEvent($worker, false));
            $this->assertSame([], array_values(array_diff(scandir($scratchDirectory) ?: [], ['.', '..'])), 'a job ended: its scratch is gone');
            $this->assertDirectoryExists($scratchDirectory, 'the directory itself stays');

            file_put_contents($scratchDirectory . '/left-before-a-restart', 'x');
            $recordingDriveQueueWorkerSubscriber->onWorkerStarted(new WorkerStartedEvent($worker));
            $this->assertFileDoesNotExist($scratchDirectory . '/left-before-a-restart', 'a new consumer starts with an empty scratch');
        } finally {
            putenv($previousScratchDirectory === false ? DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV : DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV . '=' . $previousScratchDirectory);
        }
    }

    /**
     * @param string[] $phaseLines
     */
    protected function runSupervisor(array $phaseLines): void
    {
        (new CommandTester($this->createSupervisor($phaseLines)))->execute($this->buildSupervisorArguments());
    }

    /**
     * @param string[] $phaseLines
     */
    protected function createSupervisor(array $phaseLines): ScriptedChildDriveQueueSupervise
    {
        $scriptedChildDriveQueueSupervise = new ScriptedChildDriveQueueSupervise();
        $scriptedChildDriveQueueSupervise->phaseLines = array_map('trim', $phaseLines);
        return $scriptedChildDriveQueueSupervise;
    }

    /** @return array<string, string> */
    protected function buildSupervisorArguments(): array
    {
        return ['transport' => self::QUEUE_NAME, '--consumerId' => 'test-host:drive_render', '--scratchRoot' => $this->scratchRoot, '--maxRestarts' => '1'];
    }

    protected function createReceivedEnvelope(): Envelope
    {
        return new Envelope(new DriveOfficeRenditionMessage(1), [new DriveQueueReceiptStamp(self::QUEUE_NAME, '1', null, '', '')]);
    }
}

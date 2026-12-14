<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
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
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueControlEventFile;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueDiscardFailed;
use DDD\Symfony\Commands\CloudDrive\DriveQueueRetryFailed;
use DDD\Symfony\Commands\CloudDrive\DriveQueueSupervise;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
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
 * HANDLE deadline is killed and its lease stays open for the death count, a kill in ACK closes the lease ACK_KILLED
 * (through the event file, whether the agent or the next child applies it; a stalled agent is replaced),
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
        // PHPUnit runs tearDown() after a skip in setUp() as well: nothing was set up without the test database
        if (!ServerTestEnvironment::hasDatabase()) {
            parent::tearDown();
            return;
        }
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

    /**
     * A kill in FETCH before a row was attached is no death and leaves no lease (none was written: the lease exists in
     * the store only with its message); the kill itself is recorded
     */
    public function testAKillInTheFetchPhaseWithoutAMessageIsNoDeathAndLeavesNoLease(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $this->runSupervisor([DriveQueuePhaseReport::create('FETCH', null, null, time() + 1)->toLine()]);
        $this->assertSame(['FETCH'], $driveControlStoreService->getConnection()->fetchFirstColumn('SELECT phase FROM drive_control.kills'));
        $this->assertNull($driveControlStoreService->getConnection()->fetchOne('SELECT lease_id FROM drive_control.kills'));
        $this->runPredecessorDeathCount($this->scratchRoot . '/test-host_drive_render');
        $this->assertSame(0, (int)$driveControlStoreService->getConnection()->fetchOne('SELECT count(*) FROM drive_control.leases'), 'no lease, open or closed');
        $this->assertSame(0, (int)$driveControlStoreService->getConnection()->fetchOne('SELECT count(*) FROM drive_control.deaths'), 'no death of any job');
    }

    /**
     * A kill still in FETCH after the row was attached (between the attach and the HANDLE report) is a death of that
     * job, as in 2.0.0: the lease was written with its message
     */
    public function testAKillInTheFetchPhaseAfterTheAttachIsADeathOfTheJob(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $jobUuid = '88888888-8888-4888-8888-888888888888';
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ATTACHED, $driveControlStoreService->attachMessageToLease($driveQueueLease, '8', $jobUuid, $jobUuid, 60));
        $this->runSupervisor([DriveQueuePhaseReport::create('FETCH', null, null, time() + 1)->toLine()]);
        $this->runPredecessorDeathCount($this->scratchRoot . '/test-host_drive_render');
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($driveQueueLease->leaseId));
        $this->assertSame(1, $driveControlStoreService->countDeaths(self::QUEUE_NAME, $jobUuid));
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

    public function testAnAckKillIsNoDeathEvenWhenTheAgentNeverWroteIt(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '3', '33333333-3333-4333-8333-333333333333', '33333333-3333-4333-8333-333333333333', 1);
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([DriveQueuePhaseReport::create('ACK', self::QUEUE_NAME, $driveQueueLease->leaseId, time() + 1)->toLine()]);
        // the agent never writes (a stalled control store): the kill is only in the consumer's event file
        $scriptedChildDriveQueueSupervise->isControlAgentStalled = true;
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertSame(0, (int)$driveControlStoreService->getConnection()->fetchOne('SELECT count(*) FROM drive_control.kills'));
        $this->assertNull($this->fetchLeaseOutcome($driveQueueLease->leaseId), 'the lease is still open');
        $scratchDirectory = $this->scratchRoot . '/test-host_drive_render';
        $driveQueueControlEventFile = DriveQueueControlEventFile::forScratchDirectory($scratchDirectory);
        $this->assertSame(1, $driveQueueControlEventFile->readEvents()->count(), 'the kill waits in the event file');

        // the next child starts before any agent wrote: it applies the event before it counts deaths
        $this->runPredecessorDeathCount($scratchDirectory);
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $this->fetchLeaseOutcome($driveQueueLease->leaseId));
        $this->assertSame(0, $driveControlStoreService->countDeaths(self::QUEUE_NAME, '33333333-3333-4333-8333-333333333333'), 'no death of a handled job');
        $this->assertSame(['ACK'], $driveControlStoreService->getConnection()->fetchFirstColumn('SELECT phase FROM drive_control.kills'));
        $this->assertSame(0, $driveQueueControlEventFile->readEvents()->count(), 'applied once, removed');

        // an agent or a child that applies the same event again changes nothing (idempotent by the event uuid)
        $driveQueueControlEventFile->append(DriveQueueControlEvent::fromLine(DriveQueueControlEvent::createKill('test-host:drive_render', self::QUEUE_NAME, 'ACK', $driveQueueLease->leaseId)->toLine()));
        $this->assertTrue($driveControlStoreService->applyControlEventsOfFile($driveQueueControlEventFile));
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $this->fetchLeaseOutcome($driveQueueLease->leaseId));
    }

    public function testALateAckKillCorrectsADeathTheReaperRecordedFirst(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $jobUuid = '66666666-6666-4666-8666-666666666666';
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '6', $jobUuid, $jobUuid, 1);
        $ackKill = DriveQueueControlEvent::createKill('test-host:drive_render', self::QUEUE_NAME, 'ACK', $driveQueueLease->leaseId);
        // the store was away: the kill waits in the event file, the heartbeats went stale, the reaper came first
        $this->assertSame(1, $driveControlStoreService->recordDeathOfLease($driveQueueLease->leaseId));
        $this->assertSame(DriveQueueLease::OUTCOME_DIED, $this->fetchLeaseOutcome($driveQueueLease->leaseId));
        $driveControlStoreService->applyControlEvent($ackKill);
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $this->fetchLeaseOutcome($driveQueueLease->leaseId), 'the death is corrected');
        $this->assertSame(0, $driveControlStoreService->countDeaths(self::QUEUE_NAME, $jobUuid), 'and taken off the job\'s count');
        // applied again (the agent and the next child both had it): nothing changes
        $driveControlStoreService->applyControlEvent($ackKill);
        $driveControlStoreService->applyControlEvent(DriveQueueControlEvent::createKill('test-host:drive_render', self::QUEUE_NAME, 'ACK', $driveQueueLease->leaseId));
        $this->assertSame(0, $driveControlStoreService->countDeaths(self::QUEUE_NAME, $jobUuid));
        // a real death of the same job afterwards still counts
        $nextLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($nextLease, '7', '77777777-7777-4777-8777-777777777777', $jobUuid, 1);
        $this->assertSame(1, $driveControlStoreService->recordDeathOfLease($nextLease->leaseId));
    }

    public function testAChildThatCannotApplyThePendingEventsCountsNoDeathAndFetchesNothing(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '4', '44444444-4444-4444-8444-444444444444', '44444444-4444-4444-8444-444444444444', 1);
        $scratchDirectory = $this->scratchRoot . '/test-host_drive_render';
        @mkdir($scratchDirectory, 0700, true);
        DriveQueueControlEventFile::forScratchDirectory($scratchDirectory)->append(DriveQueueControlEvent::createKill('test-host:drive_render', self::QUEUE_NAME, 'ACK', $driveQueueLease->leaseId));
        $driveControlStoreService->getConnection()->executeStatement('ALTER TABLE drive_control.kills RENAME TO kills_away');
        try {
            $this->runPredecessorDeathCount($scratchDirectory);
            $this->fail('pending events that cannot be applied stop the death count');
        } catch (DriveQueueControlException) {
        } finally {
            $driveControlStoreService->getConnection()->executeStatement('ALTER TABLE drive_control.kills_away RENAME TO kills');
        }
        $this->assertNull($this->fetchLeaseOutcome($driveQueueLease->leaseId), 'not counted as a death');
        $this->assertSame(0, $driveControlStoreService->countDeaths(self::QUEUE_NAME, '44444444-4444-4444-8444-444444444444'));
        $this->runPredecessorDeathCount($scratchDirectory);
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $this->fetchLeaseOutcome($driveQueueLease->leaseId), 'applied once the store answers');
    }

    public function testAStalledControlAgentIsReplacedAndItsPendingEventsApplied(): void
    {
        $driveControlStoreService = ServerTestDatabaseSchema::getDriveControlStoreService();
        $driveQueueLease = $driveControlStoreService->claimLease('test-host:drive_render', self::QUEUE_NAME, 10);
        $driveControlStoreService->attachMessageToLease($driveQueueLease, '5', '55555555-5555-4555-8555-555555555555', '55555555-5555-4555-8555-555555555555', 1);
        $scratchDirectory = $this->scratchRoot . '/test-host_drive_render';
        @mkdir($scratchDirectory, 0700, true);
        $pendingKill = DriveQueueControlEvent::createKill('test-host:drive_render', self::QUEUE_NAME, 'ACK', $driveQueueLease->leaseId);
        $pendingKill->occurredAt = time() - 60;
        DriveQueueControlEventFile::forScratchDirectory($scratchDirectory)->append($pendingKill);
        // a child that runs 12 s quietly; the first agent stalls, the supervisor replaces it after 2 s
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([]);
        $scriptedChildDriveQueueSupervise->childSleepSeconds = 12;
        $scriptedChildDriveQueueSupervise->stalledControlAgentStarts = 1;
        $scriptedChildDriveQueueSupervise->controlAgentStallSeconds = 2;
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertGreaterThanOrEqual(2, $scriptedChildDriveQueueSupervise->controlAgentStarts, 'the stalled agent was replaced');
        $this->assertSame(DriveQueueLease::OUTCOME_ACK_KILLED, $this->fetchLeaseOutcome($driveQueueLease->leaseId), 'the new agent applied the pending kill');
        $this->assertSame(0, DriveQueueControlEventFile::forScratchDirectory($scratchDirectory)->readEvents()->count());
    }

    public function testAFailedJobIsRetriedByTheDriveCommandAndHandledByARealConsumerWhileMessengersRetryRefuses(): void
    {
        $failedTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=' . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, [], new DriveQueueSerializer());
        $failedTransport->send(new Envelope(new DriveOfficeRenditionMessage(987655), [new SentToFailureTransportStamp(self::QUEUE_NAME)]));
        $databaseConnection = EntityManagerFactory::getInstance()->getConnection();
        $failedRowId = (string)$databaseConnection->fetchOne('SELECT id FROM messenger_messages');

        // Symfony's retry hands the worker an envelope without a lease: the consumer refuses it and ends, the row stays
        $consoleProcess = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/app/bin/console', 'messenger:failed:retry', $failedRowId, '--force', '--no-interaction'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_filter(getenv() + $_ENV, 'is_string'));
        $consoleOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $this->assertSame(70, proc_close($consoleProcess), $consoleOutput);
        $this->assertStringContainsString(DriveQueueRetryFailed::COMMAND_NAME, $consoleOutput);
        $this->assertSame([DriveDoctrineTransportFactory::FAILED_QUEUE_NAME], $databaseConnection->fetchFirstColumn('SELECT queue_name FROM messenger_messages'), 'the failed row is untouched');

        $this->assertSame(0, (new CommandTester(new DriveQueueRetryFailed()))->execute(['--id' => [$failedRowId]]));
        $commandTester = new CommandTester(new AppConsoleDriveQueueSupervise());
        $commandTester->execute(['transport' => self::QUEUE_NAME, '--consumerId' => 'test-host:drive_render', '--scratchRoot' => $this->scratchRoot, '--maxRestarts' => '1', '--limit' => '1', '--timeLimit' => '30']);
        $this->assertSame(0, (int)$databaseConnection->fetchOne('SELECT count(*) FROM messenger_messages'), 'handled and acknowledged by messenger:consume');
        $this->assertSame(
            [DriveQueueLease::OUTCOME_ACKED],
            ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->fetchFirstColumn('SELECT outcome FROM drive_control.leases WHERE message_uuid IS NOT NULL')
        );
    }

    public function testAChildThatDiesIsLoggedWithItsCauseJobAndStandardError(): void
    {
        $leaseId = '00000000-0000-4000-8000-0000000000e1';
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([
            DriveQueuePhaseReport::create('HANDLE', self::QUEUE_NAME, $leaseId, time() + 300)->toLine(),
            DriveQueueConsumerService::JOB_LINE_MARK . ' DriveDeriveBlobMessage driveBlobId=42',
        ]);
        $scriptedChildDriveQueueSupervise->childSleepSeconds = 0;
        $scriptedChildDriveQueueSupervise->childExitCode = 1;
        $scriptedChildDriveQueueSupervise->childStderr = "php: time limit exceeded `Operation canceled' @ fatal/cache.c/GetImagePixelCache/1932.\n";
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertCount(1, $scriptedChildDriveQueueSupervise->loggedDeaths);
        $loggedDeath = $scriptedChildDriveQueueSupervise->loggedDeaths[0];
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_DECODER_TIME_LIMIT, $loggedDeath['cause']);
        $this->assertSame([1, 0, 'HANDLE', $leaseId, 'DriveDeriveBlobMessage driveBlobId=42'], [$loggedDeath['exitCode'], $loggedDeath['signal'], $loggedDeath['phase'], $loggedDeath['leaseId'], $loggedDeath['job']]);
        $this->assertStringContainsString('time limit exceeded', $loggedDeath['stderrTail'], 'the standard error passed through and its tail kept');
    }

    public function testTheStandardErrorTailOfADeathIsTheDyingJobsOnly(): void
    {
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([
            'STDERR php: time limit exceeded by an earlier job that ended fine',
            DriveQueuePhaseReport::create('FETCH', self::QUEUE_NAME, null, time() + 30)->toLine(),
            DriveQueuePhaseReport::create('HANDLE', self::QUEUE_NAME, '00000000-0000-4000-8000-0000000000e2', time() + 300)->toLine(),
            'STDERR PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted',
        ]);
        $scriptedChildDriveQueueSupervise->childSleepSeconds = 0;
        $scriptedChildDriveQueueSupervise->childExitCode = 255;
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertCount(1, $scriptedChildDriveQueueSupervise->loggedDeaths);
        $loggedDeath = $scriptedChildDriveQueueSupervise->loggedDeaths[0];
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_PHP_FATAL, $loggedDeath['cause'], 'the earlier job\'s line does not colour the cause');
        $this->assertStringNotContainsString('earlier job', $loggedDeath['stderrTail']);
        $this->assertStringContainsString('Allowed memory size', $loggedDeath['stderrTail']);
    }

    public function testAKillAtADeadlineIsLoggedWithTheDeadlineThatFired(): void
    {
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([DriveQueuePhaseReport::create('FETCH', self::QUEUE_NAME, null, time() + 1)->toLine()]);
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertSame([DriveQueueSupervise::DEATH_CAUSE_DEADLINE_PREFIX . 'FETCH'], array_column($scriptedChildDriveQueueSupervise->loggedDeaths, 'cause'), 'a timeout is told apart from a crash');
    }

    public function testAChildThatEndsCleanlyIsNotKilled(): void
    {
        $scriptedChildDriveQueueSupervise = $this->createSupervisor([]);
        $scriptedChildDriveQueueSupervise->childSleepSeconds = 0;
        (new CommandTester($scriptedChildDriveQueueSupervise))->execute($this->buildSupervisorArguments());
        $this->assertSame(0, (int)ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->fetchOne('SELECT count(*) FROM drive_control.kills'));
        $this->assertSame([], $scriptedChildDriveQueueSupervise->loggedDeaths, 'no death logged');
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
            // the refusal names the waiting work: the next occurrence says which code queued it
            $this->assertStringContainsString('QueueSupervisorTest::{closure} (QueueSupervisorTest.php:', (string)$recordingDriveQueueWorkerSubscriber->findLeaveRefusal(null));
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

        $recordingDriveQueueWorkerSubscriber = new RecordingDriveQueueWorkerSubscriber();
        $recordingDriveQueueWorkerSubscriber->onMessageReceived(new WorkerMessageReceivedEvent($this->createReceivedEnvelope(), DriveDoctrineTransportFactory::FAILED_QUEUE_NAME));
        $this->assertSame(70, $recordingDriveQueueWorkerSubscriber->recordedExitCode, 'a receipt without a lease is never handled');
    }

    public function testMessengerConsumeOfTheFailedQueueRunsNothingAndFailedRemoveIsRefused(): void
    {
        $failedTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=' . DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, [], new DriveQueueSerializer());
        $failedTransport->send(new Envelope(new DriveOfficeRenditionMessage(987656), [new SentToFailureTransportStamp(self::QUEUE_NAME)]));
        $databaseConnection = EntityManagerFactory::getInstance()->getConnection();
        $failedRowBefore = $databaseConnection->fetchAssociative('SELECT id, body, headers, delivered_at FROM messenger_messages');

        [$exitCode, $consoleOutput] = $this->runConsole(['messenger:consume', DriveDoctrineTransportFactory::FAILED_QUEUE_NAME, '--limit=1', '--time-limit=3']);
        $this->assertSame(0, $exitCode, $consoleOutput);
        $this->assertSame($failedRowBefore, $databaseConnection->fetchAssociative('SELECT id, body, headers, delivered_at FROM messenger_messages'), 'not fetched, not handled');
        $this->assertSame(0, (int)ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->fetchOne('SELECT count(*) FROM drive_control.replay_ledger'));

        [$exitCode, $consoleOutput] = $this->runConsole(['messenger:failed:remove', (string)$failedRowBefore['id'], '--force', '--no-interaction']);
        $this->assertSame(70, $exitCode, $consoleOutput);
        $this->assertStringContainsString(DriveQueueDiscardFailed::COMMAND_NAME, $consoleOutput);
        $this->assertSame(1, (int)$databaseConnection->fetchOne('SELECT count(*) FROM messenger_messages'), 'the row stays');
    }

    /**
     * @param string[] $arguments
     * @return array{0: int, 1: string} the exit code and the output (test helper)
     */
    protected function runConsole(array $arguments): array
    {
        $consoleProcess = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/app/bin/console', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_filter(getenv() + $_ENV, 'is_string'));
        $consoleOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($consoleProcess), $consoleOutput];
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

    /** The start of the consumer's next child: its predecessor's pending events and deaths */
    protected function runPredecessorDeathCount(string $scratchDirectory): void
    {
        @mkdir($scratchDirectory, 0700, true);
        $previousScratchDirectory = getenv(DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV);
        putenv(DriveQueueConsumerService::CONSUMER_ID_ENV . '=test-host:drive_render');
        putenv(DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV . '=' . $scratchDirectory);
        try {
            (new DriveQueueConsumerService())->recordPredecessorDeathsOnce(ServerTestDatabaseSchema::getDriveControlStoreService());
        } finally {
            putenv(DriveQueueConsumerService::CONSUMER_ID_ENV);
            putenv($previousScratchDirectory === false ? DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV : DriveQueueConsumerService::SCRATCH_DIRECTORY_ENV . '=' . $previousScratchDirectory);
        }
    }

    protected function fetchLeaseOutcome(string $leaseId): ?string
    {
        $outcome = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->fetchOne('SELECT outcome FROM drive_control.leases WHERE lease_id = ?', [$leaseId]);
        return $outcome === false || $outcome === null ? null : (string)$outcome;
    }

    protected function createReceivedEnvelope(): Envelope
    {
        return new Envelope(new DriveOfficeRenditionMessage(1), [new DriveQueueReceiptStamp(self::QUEUE_NAME, '1', null, '', '')]);
    }
}

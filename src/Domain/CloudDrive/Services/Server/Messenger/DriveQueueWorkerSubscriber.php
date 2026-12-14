<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\MessageHandlers\DriveQueueMessageInterface;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueRetryFailed;
use DDD\Symfony\Messenger\Exceptions\WorkerStateResetFailedException;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Throwable;

/**
 * The consumer side of the job queue's control (docs/operations.md › Job queue), for drive messages only:
 *
 * - **Phases.** Reports FETCH, HANDLE and ACK with their deadlines to a supervisor ({@see DriveQueueConsumerService});
 *   the supervisor kills the child at a passed deadline.
 * - **Receipt.** A drive message handed to the bus without the transport's {@see DriveQueueReceiptStamp}, or with one
 *   without a lease, came another way (an isolation failure, a consumer of `drive_failed`): the consumer ends before
 *   the handler (exit {@see EXIT_CODE_ISOLATION_FAILURE}).
 * - **Leave checks before the ack.** A handler that left a database transaction open or work queued for after a
 *   commit never had its change committed: the consumer ends before the ack (exit 70), the row comes back after
 *   `redeliver_timeout`. The same for a fail-closed worker reset that failed (Core's
 *   {@see WorkerStateResetFailedException}): the process may hold state of another scope. And for a job whose lease is
 *   no longer live (lease fencing, {@see findLostLeaseRefusal()}): no retry, no ack.
 * - **Scratch.** The consumer's scratch directory is emptied after every job.
 *
 * Runs before Messenger's retry listener (priority 100) so an exit happens before any send or ack.
 */
class DriveQueueWorkerSubscriber implements EventSubscriberInterface
{
    /** sysexits EX_SOFTWARE: the supervisor restarts the child */
    public const int EXIT_CODE_ISOLATION_FAILURE = 70;

    public const int PRIORITY_BEFORE_RETRY = 200;

    public const int PRIORITY_LAST = -1000;

    protected ?DriveQueueSettings $driveQueueSettings = null;

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStartedEvent::class => ['onWorkerStarted', 0],
            WorkerRunningEvent::class => ['onWorkerRunning', 0],
            WorkerMessageReceivedEvent::class => ['onMessageReceived', self::PRIORITY_BEFORE_RETRY],
            WorkerMessageHandledEvent::class => [['onMessageHandledCheckLeave', self::PRIORITY_BEFORE_RETRY], ['onMessageSettled', self::PRIORITY_LAST]],
            WorkerMessageFailedEvent::class => [['onMessageFailedCheckLeave', self::PRIORITY_BEFORE_RETRY], ['onMessageSettled', self::PRIORITY_LAST]],
        ];
    }

    public function onWorkerStarted(WorkerStartedEvent $workerStartedEvent): void
    {
        // a consumer of an ingest queue is the only process that may scan in multi-tenant mode (§3.3.17)
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        $driveMalwareScannersService->markConsumedTransports($workerStartedEvent->getWorker()->getMetadata()->getTransportNames());
        $this->getDriveQueueConsumerService()->emptyScratchDirectory();
        $this->reportPhase(DriveQueueConsumerService::PHASE_FETCH, '', null, $this->getDriveQueueSettings()->fetchDeadlineSeconds);
    }

    public function onWorkerRunning(WorkerRunningEvent $workerRunningEvent): void
    {
        if (!$workerRunningEvent->isWorkerIdle()) {
            // a job ended (acknowledged): nothing it wrote to its scratch directory reaches the next one
            $this->getDriveQueueConsumerService()->emptyScratchDirectory();
        }
        $this->reportPhase(DriveQueueConsumerService::PHASE_FETCH, '', null, $this->getDriveQueueSettings()->fetchDeadlineSeconds + 2);
    }

    public function onMessageReceived(WorkerMessageReceivedEvent $workerMessageReceivedEvent): void
    {
        $envelope = $workerMessageReceivedEvent->getEnvelope();
        if (!$envelope->getMessage() instanceof DriveQueueMessageInterface) {
            return;
        }
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        if (!$driveQueueReceiptStamp instanceof DriveQueueReceiptStamp) {
            $this->endConsumer($envelope, $envelope->last(SentToFailureTransportStamp::class) !== null || $workerMessageReceivedEvent->getReceiverName() === DriveDoctrineTransportFactory::FAILED_QUEUE_NAME
                ? 'messenger:failed:retry cannot run a drive job (no lease, no replay check); retry it with ' . DriveQueueRetryFailed::COMMAND_NAME
                : 'a drive message reached the worker without the drive transport\'s receipt (' . $workerMessageReceivedEvent->getReceiverName() . ')');
            return;
        }
        if ($driveQueueReceiptStamp->leaseId === null) {
            // no lease, no replay, age or death check, no ledger entry at the ack: never handled (drive_failed is never
            // consumed; its jobs go back with app:drive:queue:retry-failed)
            $this->endConsumer($envelope, 'a drive job without a lease (' . $workerMessageReceivedEvent->getReceiverName() . '); failed jobs go back with ' . DriveQueueRetryFailed::COMMAND_NAME);
            return;
        }
        $this->reportPhase(
            DriveQueueConsumerService::PHASE_HANDLE,
            $driveQueueReceiptStamp->queueName,
            $driveQueueReceiptStamp->leaseId,
            $this->getDriveQueueSettings()->getHandleDeadlineSeconds($driveQueueReceiptStamp->queueName)
        );
        $this->getDriveQueueConsumerService()->reportJobSubject($envelope->getMessage()::class, static::describeJobSubject($envelope->getMessage()));
    }

    /**
     * The subject of a drive job for the supervisor's death log line: the job's `drive…Id` fields (`driveBlobId=42`,
     * comma-separated); ids only, never names or contents. Null without one.
     */
    public static function describeJobSubject(object $message): ?string
    {
        $subjectParts = [];
        foreach (get_object_vars($message) as $propertyName => $value) {
            if (is_int($value) && preg_match('/^drive[A-Za-z]*Id$/', (string)$propertyName) === 1) {
                $subjectParts[] = $propertyName . '=' . $value;
            }
        }
        return $subjectParts !== [] ? implode(',', $subjectParts) : null;
    }

    public function onMessageHandledCheckLeave(WorkerMessageHandledEvent $workerMessageHandledEvent): void
    {
        $this->checkLeave($workerMessageHandledEvent->getEnvelope(), null);
    }

    public function onMessageFailedCheckLeave(WorkerMessageFailedEvent $workerMessageFailedEvent): void
    {
        $this->checkLeave($workerMessageFailedEvent->getEnvelope(), $workerMessageFailedEvent->getThrowable());
    }

    public function onMessageSettled(WorkerMessageHandledEvent|WorkerMessageFailedEvent $workerMessageEvent): void
    {
        $driveQueueReceiptStamp = $workerMessageEvent->getEnvelope()->last(DriveQueueReceiptStamp::class);
        if (!$driveQueueReceiptStamp instanceof DriveQueueReceiptStamp) {
            return;
        }
        $this->reportPhase(DriveQueueConsumerService::PHASE_ACK, $driveQueueReceiptStamp->queueName, $driveQueueReceiptStamp->leaseId, $this->getDriveQueueSettings()->ackDeadlineSeconds);
    }

    /**
     * Why the consumer must end before the ack, or null: an open transaction, work queued for after a commit, a failed
     * fail-closed reset.
     */
    public function findLeaveRefusal(?Throwable $throwable): ?string
    {
        for ($cause = $throwable; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof WorkerStateResetFailedException) {
                return 'the fail-closed worker reset failed: ' . $cause->getMessage();
            }
        }
        if (EntityManagerFactory::getInstance()->getConnection()->isTransactionActive()) {
            return 'the handler left a database transaction open';
        }
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        if ($driveAfterCommitService->hasPending()) {
            return 'the handler left work queued for after a commit that never happened (' . implode(', ', $driveAfterCommitService->describePending()) . ')';
        }
        return null;
    }

    /**
     * Lease fencing before the ack and before Symfony's retry: a job whose lease is no longer live (another consumer
     * took the row over after the deadline) ends its consumer here, so neither a retry is sent nor the ack tried (the
     * ack would be refused anyway, {@see DriveControlStoreService::closeLease()}). Null while the lease is live, and
     * when the store cannot answer (the ack then fails closed and keeps the row).
     */
    public function findLostLeaseRefusal(Envelope $envelope): ?string
    {
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        if (!$driveQueueReceiptStamp instanceof DriveQueueReceiptStamp || $driveQueueReceiptStamp->leaseId === null) {
            return null;
        }
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            return $driveControlStoreService->isLeaseLive($driveQueueReceiptStamp->leaseId)
                ? null
                : 'the lease ' . $driveQueueReceiptStamp->leaseId . ' was taken over or closed while the handler ran (no retry, no ack: the live holder runs the job)';
        } catch (Throwable) {
            return null;
        }
    }

    protected function checkLeave(Envelope $envelope, ?Throwable $throwable): void
    {
        if (!$envelope->getMessage() instanceof DriveQueueMessageInterface) {
            return;
        }
        $leaveRefusal = $this->findLeaveRefusal($throwable) ?? $this->findLostLeaseRefusal($envelope);
        if ($leaveRefusal !== null) {
            $this->endConsumer($envelope, $leaveRefusal);
        }
    }

    /**
     * Ends the consumer before the ack: the lease is closed ABANDONED (no death of the job, no ledger entry), the row
     * comes back after redeliver_timeout.
     */
    protected function endConsumer(Envelope $envelope, string $reason): void
    {
        @fwrite(STDERR, 'The drive consumer ends before the ack: ' . $reason . "\n");
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        try {
            if ($driveQueueReceiptStamp instanceof DriveQueueReceiptStamp && $driveQueueReceiptStamp->leaseId !== null) {
                /** @var DriveControlStoreService $driveControlStoreService */
                $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
                $driveControlStoreService->closeLease($driveQueueReceiptStamp->leaseId, DriveQueueLease::OUTCOME_ABANDONED);
            }
        } catch (Throwable) {
        }
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                DriveQueueControlException::withMessage('The drive consumer ends before the ack: ' . $reason),
                LogLevel::ERROR,
                [
                    'messageClass' => $envelope->getMessage()::class,
                    'queue' => $driveQueueReceiptStamp?->queueName,
                    'messageId' => $driveQueueReceiptStamp?->messageId,
                ],
                false,
                IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER
            );
        } catch (Throwable) {
        }
        $this->terminateConsumer(self::EXIT_CODE_ISOLATION_FAILURE);
    }

    /** Ends the process (a test subclass records the code instead) */
    protected function terminateConsumer(int $exitCode): void
    {
        exit($exitCode);
    }

    protected function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds): void
    {
        $this->getDriveQueueConsumerService()->reportPhase($phase, $queueName, $leaseId, $deadlineSeconds);
    }

    protected function getDriveQueueSettings(): DriveQueueSettings
    {
        return $this->driveQueueSettings ??= DriveQueueSettings::fromConfig();
    }

    protected function getDriveQueueConsumerService(): DriveQueueConsumerService
    {
        /** @var DriveQueueConsumerService $driveQueueConsumerService */
        $driveQueueConsumerService = DDDService::instance()->getService(DriveQueueConsumerService::class);
        return $driveQueueConsumerService;
    }
}

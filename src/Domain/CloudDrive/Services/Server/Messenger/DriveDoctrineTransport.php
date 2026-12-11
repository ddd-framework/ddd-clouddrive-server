<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveMessageDeliveryLimitExceededException;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * Symfony's Doctrine transport on a {@see DriveDoctrineConnection}: a received job carries its delivery count
 * ({@see DriveDeliveryCountStamp}), and a job delivered more often than `maxDeliveries` (its handler took the worker
 * down every time: out of memory, a segfault, a kill, none of which Messenger counts as a failed attempt) is never
 * handed out again: it goes to the failed queue as Messenger's failure transport would send it (`SentToFailureTransportStamp`
 * of its transport, the error in an `ErrorDetailsStamp`, so `messenger:failed:show` / `retry` work) and the issues log
 * gets an error. The failed queue itself is never checked (a retry from it starts a fresh row).
 */
#[Exclude]
class DriveDoctrineTransport extends DoctrineTransport
{
    public function __construct(
        protected DriveDoctrineConnection $driveDoctrineConnection,
        protected SerializerInterface $driveSerializer,
        protected int $maxDeliveries,
        protected string $failedQueueName,
        protected string $transportName
    ) {
        parent::__construct($driveDoctrineConnection, $driveSerializer);
    }

    /**
     * @return Envelope[]
     * @throws Throwable
     */
    public function get(): iterable
    {
        $envelopes = [];
        foreach (parent::get() as $envelope) {
            $messageId = (string)$envelope->last(TransportMessageIdStamp::class)?->getId();
            $deliveryCount = $this->driveDoctrineConnection->takeDeliveryCountOfFetchedMessage($messageId);
            if ($this->isDeliveryLimitExceeded($deliveryCount)) {
                $this->moveToFailedQueue($envelope, $messageId, $deliveryCount);
                continue;
            }
            $envelopes[] = $envelope->with(new DriveDeliveryCountStamp($deliveryCount));
        }
        return $envelopes;
    }

    public function isDeliveryLimitExceeded(int $deliveryCount): bool
    {
        return $this->maxDeliveries > 0
            && $deliveryCount > $this->maxDeliveries
            && $this->driveDoctrineConnection->getQueueName() !== $this->failedQueueName;
    }

    public function getMaxDeliveries(): int
    {
        return $this->maxDeliveries;
    }

    /**
     * @throws Throwable
     */
    protected function moveToFailedQueue(Envelope $envelope, string $messageId, int $deliveryCount): void
    {
        $queueName = $this->driveDoctrineConnection->getQueueName();
        $driveMessageDeliveryLimitExceededException = DriveMessageDeliveryLimitExceededException::forMessage(
            $envelope->getMessage()::class,
            $queueName,
            $messageId,
            $deliveryCount,
            $this->maxDeliveries
        );
        $failedEnvelope = $envelope
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(
                new SentToFailureTransportStamp($this->transportName),
                new DelayStamp(0),
                new RedeliveryStamp(0),
                ErrorDetailsStamp::create($driveMessageDeliveryLimitExceededException)
            );
        $this->driveDoctrineConnection->moveToQueue($messageId, $this->driveSerializer->encode($failedEnvelope), $this->failedQueueName);
        $this->logDeliveryLimitExceeded($driveMessageDeliveryLimitExceededException, $messageId);
    }

    protected function logDeliveryLimitExceeded(DriveMessageDeliveryLimitExceededException $driveMessageDeliveryLimitExceededException, string $messageId): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($driveMessageDeliveryLimitExceededException, LogLevel::ERROR, [
                'messageClass' => $driveMessageDeliveryLimitExceededException->messageClass,
                'queue' => $driveMessageDeliveryLimitExceededException->queueName,
                'transport' => $this->transportName,
                'messageId' => $messageId,
                'deliveryCount' => $driveMessageDeliveryLimitExceededException->deliveryCount,
                'maxDeliveries' => $this->maxDeliveries,
                'failedQueue' => $this->failedQueueName,
            ]);
        } catch (Throwable) {
            // the job is already in the failed queue; a log that cannot be written never takes the worker down
        }
    }
}

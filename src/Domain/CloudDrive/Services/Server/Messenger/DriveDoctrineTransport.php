<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueSelector;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueFailure;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveFailedQueueCommandRefusedException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveMessageDeliveryLimitExceededException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueLeaseLostException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueDiscardFailed;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceivedStamp;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * Symfony's Doctrine transport on a {@see DriveDoctrineConnection}, with the queue control of 2.0.0
 * (docs/operations.md › Job queue):
 *
 * - **Lease with the message.** Before a fetch the consumer checks that the control store is available (memoised, no
 *   statement per poll) and claims a lease in memory; the lease row is written only when a fetched row is attached to
 *   it (its uuid, origin and the handler's deadline, inserted in the transaction that checks the ledger under the
 *   uuid's lock, {@see DriveControlStoreService::attachMessageToLease()}): an empty poll writes nothing to the store.
 *   Ack and reject close it **before** they delete the row (an ack also writes the uuid into the replay ledger, the only once-only guard;
 *   a reject does not: a failed job keeps its uuid); a control store that fails there keeps the row. Both are fenced:
 *   a lease that is no longer live (taken over after its deadline) records nothing and deletes no row
 *   ({@see DriveControlStoreService::closeLease()} throws {@see DriveQueueLeaseLostException}).
 * - **Size first, then MAC, then schema.** The connection refuses an oversized row in SQL; the serializer refuses a
 *   row whose MAC does not verify or that leaves its flat schema. A refused row is moved RAW (body and MAC untouched)
 *   to `drive_failed` with its reason in {@see DriveDoctrineConnection::REFUSAL_HEADER} — never deleted, never handed
 *   to a worker — and the issues log gets an error.
 * - **Replay and deaths.** A row whose uuid is in the ledger, or older than `queue.maxMessageAgeSeconds` (unless the
 *   control store holds an unfinished failure of exactly that uuid), is REPLAYED;
 *   a job (`originUuid`) that took a consumer down `queue.maxDeathsPerJob` times is REPEATED_WORKER_DEATH.
 * - **Without the control store** (code before schema, store unreachable) the transport fails closed: it fetches
 *   nothing, and a row fetched before the store failed is released unhandled. The 1.0.3 delivery counter of the row
 *   headers and `jobs.maxDeliveries` ({@see DriveDeliveryCountStamp}) stay on as a second line.
 *
 * Every received envelope carries a {@see DriveQueueReceiptStamp}. The failed queue is never checked: its rows are
 * listed and retried by `messenger:failed:*`, and a refused row in it is listed as such, never deleted.
 */
#[Exclude]
class DriveDoctrineTransport extends DoctrineTransport
{
    /**
     * An admission that expired before the attach is a stall of its tenant when the tenant's own time is the larger
     * share of the time the admission ran (more than this), judged once at its close; an expiry the platform's time
     * mostly caused is no evidence against the tenant
     */
    public const float EXPIRED_ADMISSION_TENANT_SHARE = 0.5;

    /**
     * The admission whose tenant time is measured now, when its measure started, the seconds measured, the start of the
     * open tenant span
     */
    protected ?string $measuredAdmissionId = null;

    protected float $measuredAdmissionStartedAt = 0.0;

    protected float $measuredTenantSeconds = 0.0;

    protected ?float $tenantSpanStartedAt = null;

    /** The admission whose attach found it expired with the tenant's time the larger share: closed as a stall */
    protected ?string $expiredStallAdmissionId = null;

    protected ?DriveQueueSettings $driveQueueSettings = null;

    /** The stamps a failed job carries under its MAC; a worker gets a retried failed job without them */
    public const array FAILURE_STAMP_CLASSES = [
        SentToFailureTransportStamp::class,
        ErrorDetailsStamp::class,
        RedeliveryStamp::class,
        DelayStamp::class,
    ];

    protected bool $isFailedQueueConsumeRefusalLogged = false;

    /** The deaths of the job whose row {@see findControlRefusal()} checked last (handed to the consumer at the attach) */
    protected int $lastCheckedJobDeathCount = 0;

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
     * The next job. Single-tenant: from the one database. Multi-tenant (docs/operations.md › Tenants › Job queue): the
     * tenants are asked in the order of {@see DriveTenantQueueSelector} — each one entered, its own queue table read,
     * left again when it has no due job; a job is handed out with its tenant still active and the receipt names that
     * tenant. Ack and reject run under it and leave it ({@see ack()}, {@see reject()}).
     *
     * @return Envelope[]
     * @throws Throwable
     */
    public function get(): iterable
    {
        $driveTenantContextService = $this->getDriveTenantContextService();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            $this->driveDoctrineConnection->bindToActiveScope();
            return $this->getFromActiveScope();
        }
        if ($driveTenantContextService->getActiveTenant() !== null) {
            // a job is still in hand (its ack or reject has not left the tenant): an isolation failure, never a second job
            throw DriveTenantIsolationException::withMessage('A job is fetched while a tenant is active.');
        }
        $queueName = $this->driveDoctrineConnection->getQueueName();
        if ($queueName === $this->failedQueueName) {
            return $this->getFromActiveScope();
        }
        $driveTenantRegistry = $driveTenantContextService->getRegistry();
        $driveControlStoreService = $this->getDriveControlStoreService();
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        $driveQueueSettings = $this->getDriveQueueSettings();
        $driveQueueConsumerService = $this->getDriveQueueConsumerService();
        if (!$this->reconcileConsumerBeforeAdmission($driveQueueConsumerService)) {
            return [];
        }
        $askedTenantIds = [];
        foreach ($driveTenantRegistry->tenants->getIds() as $ignored) {
            // one tenant per admission, admitted atomically for every consumer of the queue (shares, breakers,
            // quarantine, live consumers); a state nobody can read admits nothing
            // the admission's deadline runs from inside this call (the store's transaction time): its time so far is
            // the platform's and counts into the admission's whole lifetime
            $admissionRequestedAt = $this->findNowSeconds();
            try {
                $driveTenantAdmission = $driveControlStoreService->admitTenantFetch(
                    $driveTenantRegistry,
                    $queueName,
                    $driveQueueConsumerService->getConsumerId(),
                    $driveQueueSettings->fetchDeadlineSeconds,
                    $driveQueueSettings->heartbeatStaleSeconds,
                    $askedTenantIds
                );
            } catch (Throwable $throwable) {
                $this->logControlFailure('admitting a fetch; no tenant was asked', $throwable);
                return [];
            }
            if ($driveTenantAdmission === null || $driveTenantAdmission->tenantId === '') {
                return [];
            }
            $askedTenantIds[] = $driveTenantAdmission->tenantId;
            $this->startMeasureOfAdmission($driveTenantAdmission, $admissionRequestedAt);
            $driveTenant = $driveTenantRegistry->findServedTenant($driveTenantAdmission->tenantId);
            if ($driveTenant === null) {
                $this->closeAdmissionLogged($driveTenantAdmission);
                continue;
            }
            // the fetch deadline per tenant: the supervisor kills a fetch that waits on one tenant (its kill names the
            // admission, so it counts for the tenant's breaker), never one that asked many tenants in turn. Entering
            // the tenant runs statements on its database (its time: its identity, its roles, its direct host, their
            // rollbacks, each bounded by a statement timeout) and asks the control store (the platform's time: the
            // identity claim and the trust check's questions to the store), reported query by query by the context
            // service; after a failed store step the time stays the platform's up to the close
            $this->attributeFetchTo($driveTenantAdmission, false);
            $driveTenantContextService->setControlStoreTimeReporter(fn(bool $isControlStoreTime) => $this->attributeFetchTo($driveTenantAdmission, $isControlStoreTime));
            try {
                $driveTenantContextService->enterTenant($driveTenant);
                $driveTenantContextService->setControlStoreTimeReporter(null);
                $this->driveDoctrineConnection->bindToActiveScope();
                $envelopes = $this->getFromActiveScope($driveTenantAdmission);
            } catch (DriveTenantUnavailableException|DBALException|TransportException $tenantFailure) {
                $driveTenantContextService->setControlStoreTimeReporter(null);
                $driveTenantContextService->abandonTenant();
                // what follows runs on the control store (the breaker, the close): the platform's time
                $this->attributeFetchTo($driveTenantAdmission, true);
                // the tenant's own database or secrets: its breaker counts it, the other tenants are asked; the
                // control store failing to confirm it is the platform's cause, counted for nobody
                if (!$tenantFailure instanceof DriveTenantUnavailableException || !$tenantFailure->isPlatformCause) {
                    $driveTenantBreakerService->recordFailure($driveTenant);
                }
                $this->closeAdmissionLogged($driveTenantAdmission);
                $this->logIssue(DriveQueueControlException::withMessage('A tenant could not be asked for a job (' . $tenantFailure::class . ')'), ['queue' => $queueName, 'tenant' => $driveTenant->id]);
                continue;
            } catch (Throwable $throwable) {
                $driveTenantContextService->setControlStoreTimeReporter(null);
                $driveTenantContextService->abandonTenant();
                $this->attributeFetchTo($driveTenantAdmission, true);
                $this->closeAdmissionLogged($driveTenantAdmission);
                throw $throwable;
            }
            if ($envelopes !== []) {
                // the lease replaced the admission at the attach; a refused or released row leaves it to close here
                $this->closeAdmissionLogged($driveTenantAdmission);
                return $envelopes;
            }
            // the admission stays until the last statement on the tenant's database of this fetch (the next due time,
            // the leave): a kill at the fetch deadline while one of them hangs is still the tenant's (its breaker);
            // the control store's statements in between are the platform's
            $this->attributeFetchTo($driveTenantAdmission, false);
            $nextAvailableAt = null;
            $isNextAvailableAtRead = false;
            try {
                $nextAvailableAt = $this->driveDoctrineConnection->findNextAvailableAt();
                $isNextAvailableAtRead = true;
            } catch (Throwable $throwable) {
                $this->logControlFailure('reading the next due time of tenant ' . $driveTenant->id . '; its hint stays', $throwable);
            }
            $driveTenantContextService->leaveTenant();
            $this->attributeFetchTo($driveTenantAdmission, true);
            if ($isNextAvailableAtRead) {
                $this->noteTenantQueueQuietly(
                    fn () => $driveControlStoreService->noteTenantQueueEmpty($queueName, $driveTenantAdmission->tenantId, $driveTenantAdmission->hintSequence, $nextAvailableAt),
                    $driveTenantAdmission->tenantId,
                    DriveControlStoreService::BOOKKEEPING_HINT_EMPTY
                );
            }
            $this->closeAdmissionLogged($driveTenantAdmission);
        }
        return [];
    }

    /**
     * Multi-tenant: before any tenant is chosen, this consumer's own leftovers are settled — the supervisor's pending
     * control events, the deaths of its predecessor's live leases and a lease an attach may have written before its
     * commit answer was lost. Those leases count against their tenants' shares: settled only after an admission, a
     * dead predecessor's lease would keep its tenant's burst full and the admission that leads to the cleanup would
     * never come. False when the store cannot do it: nothing is fetched (fail closed, logged).
     */
    protected function reconcileConsumerBeforeAdmission(DriveQueueConsumerService $driveQueueConsumerService): bool
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        try {
            if (!$driveControlStoreService->isAvailable()) {
                return false;
            }
            $driveQueueConsumerService->recordPredecessorDeathsOnce($driveControlStoreService);
            $driveQueueConsumerService->closePossiblyWrittenLeases($driveControlStoreService);
            return true;
        } catch (Throwable $throwable) {
            $driveControlStoreService->markUnavailableAfterFailure($throwable);
            $this->logControlFailure('settling this consumer\'s leftovers before choosing a tenant (pending control events, predecessor deaths, a possibly written lease)', $throwable);
            return false;
        }
    }

    /**
     * Multi-tenant: tells the supervisor whose time the fetch spends now. The admission is always named; while
     * statements run on its tenant's database the time is the tenant's (a kill at the deadline counts once for that
     * tenant's breaker), while they run on the control store it is the platform's (`$isPlatformTime`: the kill counts
     * for nobody, also when the admission expired meanwhile), so a slow control store is never blamed on a tenant.
     * Each report starts the fetch deadline anew.
     */
    protected function attributeFetchTo(DriveTenantAdmission $driveTenantAdmission, bool $isPlatformTime): void
    {
        $this->measureTenantTimeOfAdmission($driveTenantAdmission, $isPlatformTime);
        $this->getDriveQueueConsumerService()->reportPhase(
            DriveQueueConsumerService::PHASE_FETCH,
            $this->driveDoctrineConnection->getQueueName(),
            $driveTenantAdmission->admissionId,
            $this->getDriveQueueSettings()->fetchDeadlineSeconds,
            $isPlatformTime
        );
    }

    /**
     * Starts the measure of an admission at the moment it was asked for (before the store's transaction that starts its
     * deadline): the time up to its first attribution is the platform's
     */
    protected function startMeasureOfAdmission(DriveTenantAdmission $driveTenantAdmission, float $admissionRequestedAt): void
    {
        $this->measuredAdmissionId = $driveTenantAdmission->admissionId;
        $this->measuredAdmissionStartedAt = $admissionRequestedAt;
        $this->measuredTenantSeconds = 0.0;
        $this->tenantSpanStartedAt = null;
    }

    /**
     * Adds up the time a fetch spends on its admission's tenant (the spans reported as the tenant's, never the
     * platform's), so its close can tell a stall the supervisor never sees: every phase under its deadline, all of
     * them together past it
     */
    protected function measureTenantTimeOfAdmission(DriveTenantAdmission $driveTenantAdmission, bool $isPlatformTime): void
    {
        $now = $this->findNowSeconds();
        if ($this->measuredAdmissionId !== $driveTenantAdmission->admissionId) {
            $this->measuredAdmissionId = $driveTenantAdmission->admissionId;
            $this->measuredAdmissionStartedAt = $now;
            $this->measuredTenantSeconds = 0.0;
            $this->tenantSpanStartedAt = null;
        }
        if ($this->tenantSpanStartedAt !== null) {
            $this->measuredTenantSeconds += max(0.0, $now - $this->tenantSpanStartedAt);
        }
        $this->tenantSpanStartedAt = $isPlatformTime ? null : $now;
    }

    protected function getDriveTenantContextService(): DriveTenantContextService
    {
        return DriveTenantContextService::instance();
    }

    /**
     * A fetch of the tenant whose admission expired before the attach: a stall of the tenant when its own measured time
     * is the larger share of the admission's time so far ({@see EXPIRED_ADMISSION_TENANT_SHARE}), closed as one at the
     * admission's close, once for it ({@see DriveControlStoreService::closeTenantAdmissionAsStall()}); otherwise the
     * platform's time caused the expiry and nothing is counted
     */
    protected function noteExpiredAttach(?DriveTenantAdmission $driveTenantAdmission): void
    {
        if ($driveTenantAdmission === null || $driveTenantAdmission->tenantId === '') {
            return;
        }
        if ($this->findTenantShareOfAdmission($driveTenantAdmission) > self::EXPIRED_ADMISSION_TENANT_SHARE) {
            $this->expiredStallAdmissionId = $driveTenantAdmission->admissionId;
        }
    }

    /**
     * The tenant's share (0 to 1) of the time an admission has run so far (from the request that admitted it, its
     * admission transaction included), by the tenant-time measure
     */
    protected function findTenantShareOfAdmission(DriveTenantAdmission $driveTenantAdmission): float
    {
        if ($this->measuredAdmissionId !== $driveTenantAdmission->admissionId) {
            return 0.0;
        }
        $elapsedSeconds = $this->findNowSeconds() - $this->measuredAdmissionStartedAt;
        return $elapsedSeconds <= 0.0 ? 0.0 : min(1.0, $this->findMeasuredTenantSecondsOfAdmission($driveTenantAdmission) / $elapsedSeconds);
    }

    /**
     * The tenant time measured for an admission so far (its open tenant span included); 0 for an admission not measured
     */
    protected function findMeasuredTenantSecondsOfAdmission(DriveTenantAdmission $driveTenantAdmission): float
    {
        if ($this->measuredAdmissionId !== $driveTenantAdmission->admissionId) {
            return 0.0;
        }
        $openSpanSeconds = $this->tenantSpanStartedAt === null ? 0.0 : max(0.0, $this->findNowSeconds() - $this->tenantSpanStartedAt);
        return $this->measuredTenantSeconds + $openSpanSeconds;
    }

    /** The clock of the tenant-time measure (seconds, fractions) */
    protected function findNowSeconds(): float
    {
        return microtime(true);
    }

    /**
     * Closes an admission; a close that fails is logged. A fetch that spent the whole fetch deadline on the tenant's
     * database ({@see measureTenantTimeOfAdmission()}) closes it as a stall of the tenant, counted once for its breaker
     * (N phases each under the supervisor's deadline never escape it); the platform's time is never counted.
     */
    protected function closeAdmissionLogged(DriveTenantAdmission $driveTenantAdmission): void
    {
        $isStall = false;
        if ($this->measuredAdmissionId === $driveTenantAdmission->admissionId) {
            // the close runs on the control store: the platform's time, on every path (a kill there counts for nobody)
            $this->attributeFetchTo($driveTenantAdmission, true);
            $isStall = $this->measuredTenantSeconds >= $this->getDriveQueueSettings()->fetchDeadlineSeconds
                || $this->expiredStallAdmissionId === $driveTenantAdmission->admissionId;
        }
        if ($this->expiredStallAdmissionId === $driveTenantAdmission->admissionId) {
            $this->expiredStallAdmissionId = null;
        }
        try {
            if ($isStall) {
                $this->getDriveControlStoreService()->closeTenantAdmissionAsStall($driveTenantAdmission);
            } else {
                $this->getDriveControlStoreService()->closeTenantAdmission($driveTenantAdmission);
            }
        } catch (Throwable $throwable) {
            $this->logControlFailure('closing the fetch admission of tenant ' . $driveTenantAdmission->tenantId, $throwable);
        }
    }

    /**
     * A hint step that must not fail the fetch or the send: a failure is logged and counted per tenant and operation
     * ({@see DriveControlStoreService::recordBookkeepingFailure()}, `drive_tenant_bookkeeping_failures_total`)
     */
    protected function noteTenantQueueQuietly(callable $note, string $tenantId, string $operation): void
    {
        try {
            $note();
        } catch (Throwable $throwable) {
            $this->logControlFailure('noting the queue hint of tenant ' . $tenantId . ' (' . $operation . ')', $throwable);
            $this->getDriveControlStoreService()->recordBookkeepingFailure($tenantId, $operation);
        }
    }

    /**
     * Multi-tenant: the operation runs on the active tenant's database; without a tenant it fails closed.
     */
    protected function bindToActiveTenant(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode()) {
            $driveTenantContextService->requireActiveTenant();
        }
        // single-tenant the active scope is the DEFAULT one: the same connection (a process that served tenants
        // before, a test suite, never keeps a tenant's)
        $this->driveDoctrineConnection->bindToActiveScope();
    }

    /**
     * Multi-tenant: ack and reject only under the tenant the receipt names (I2), and the tenant is left afterwards
     * (also when they fail: the consumer then ends).
     */
    protected function runUnderReceiptTenant(Envelope $envelope, callable $work): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            $work();
            return;
        }
        try {
            $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
            if ($driveQueueReceiptStamp instanceof DriveQueueReceiptStamp && $driveQueueReceiptStamp->tenantId !== $driveTenantContextService->requireActiveTenant()->id) {
                throw DriveTenantIsolationException::withMessage('A job is settled under another tenant than the one it came from.');
            }
            $this->bindToActiveTenant();
            $work();
        } finally {
            $driveTenantContextService->abandonTenant();
        }
    }

    /**
     * Multi-tenant: `$driveTenantAdmission` is the fetch admission of the active tenant; the lease of a fetched row
     * replaces it atomically, or the row goes back when it expired ({@see DriveControlStoreService::attachMessageToLease()}).
     *
     * @return Envelope[]
     * @throws Throwable
     */
    protected function getFromActiveScope(?DriveTenantAdmission $driveTenantAdmission = null): iterable
    {
        $queueName = $this->driveDoctrineConnection->getQueueName();
        $isFailedQueue = $queueName === $this->failedQueueName;
        if ($isFailedQueue) {
            // drive_failed is never consumed (`messenger:consume drive_failed` or `--all`): a row there would run
            // without a lease, so without replay, age or death check; failed jobs go back by app:drive:queue:retry-failed
            $this->logFailedQueueConsumeRefusedOnce();
            return [];
        }
        $driveQueueSettings = $this->getDriveQueueSettings();
        $driveQueueConsumerService = $this->getDriveQueueConsumerService();
        if ($driveTenantAdmission !== null) {
            $this->attributeFetchTo($driveTenantAdmission, true);
        }
        $driveQueueLease = $isFailedQueue ? null : $this->claimLease($driveQueueConsumerService, $queueName, $driveQueueSettings);
        if (!$isFailedQueue && $driveQueueLease === null) {
            // fail closed: without a lease there is no replay, age or death check, so nothing is fetched (the control
            // store is tried again after DriveControlStoreService::AVAILABILITY_RECHECK_SECONDS; logged there)
            return [];
        }
        $driveQueueConsumerService->setCurrentLeaseId(null);
        if ($driveTenantAdmission !== null) {
            $this->attributeFetchTo($driveTenantAdmission, false);
        }
        try {
            $doctrineEnvelope = $this->driveDoctrineConnection->get($driveQueueSettings->maxRowBytes);
            if ($driveTenantAdmission !== null) {
                // the queue control's checks run on the control store: the platform's time
                $this->attributeFetchTo($driveTenantAdmission, true);
            }
        } catch (RetryableException) {
            $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
            return [];
        } catch (DBALException $dbalException) {
            $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
            throw new TransportException($dbalException->getMessage(), 0, $dbalException);
        }
        if ($doctrineEnvelope === null) {
            $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
            return [];
        }
        $messageId = (string)$doctrineEnvelope['id'];
        if (isset($doctrineEnvelope[DriveDoctrineConnection::OVERSIZED_ROW_KEY])) {
            $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
            $this->logRefusedRow(
                DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_OVERSIZED, $doctrineEnvelope[DriveDoctrineConnection::OVERSIZED_ROW_KEY] . ' bytes, never read'),
                $messageId
            );
            return [];
        }
        $headers = is_array($doctrineEnvelope['headers'] ?? null) ? $doctrineEnvelope['headers'] : [];
        try {
            $envelope = $this->driveSerializer->decode(['body' => (string)($doctrineEnvelope['body'] ?? ''), 'headers' => $headers]);
        } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
            if (!$isFailedQueue) {
                $this->refuseRow($messageId, $headers, $driveQueueRowRefusedException, $driveQueueLease);
            }
            return [];
        }
        if (!$isFailedQueue && !DriveQueueJsonCodec::isMessageClassOfQueue($envelope->getMessage()::class, $queueName)) {
            // the MAC does not cover queue_name: a signed job moved to another queue by a database writer
            $this->refuseRow(
                $messageId,
                $headers,
                DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, $envelope->getMessage()::class . ' is no job of queue ' . $queueName),
                $driveQueueLease
            );
            return [];
        }
        $identity = $envelope->last(DriveMessageIdentityStamp::class);
        $deliveryCount = $this->driveDoctrineConnection->takeDeliveryCountOfFetchedMessage($messageId);
        if (!$isFailedQueue && $driveQueueLease !== null && !$identity instanceof DriveMessageIdentityStamp && DriveQueueJsonCodec::isQueueMessageClass($envelope->getMessage()::class)) {
            $this->refuseRow($messageId, $headers, DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'a drive job without its identity'), $driveQueueLease);
            return [];
        }
        if (!$isFailedQueue && $driveQueueLease !== null && $identity instanceof DriveMessageIdentityStamp) {
            $isAttachAttempted = false;
            try {
                if ($this->getDriveControlStoreService()->isRowOfCompletedLease($messageId, $identity->uuid)) {
                    // its consumer recorded the outcome and died before the delete: the delete is finished here
                    $this->driveDoctrineConnection->ack($messageId);
                    $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
                    return [];
                }
                $refusal = $this->findControlRefusal($identity, $queueName, $driveQueueSettings);
                if ($refusal === null) {
                    $isAttachAttempted = true;
                    $attachResult = $this->getDriveControlStoreService()->attachMessageToLease(
                        $driveQueueLease,
                        $messageId,
                        $identity->uuid,
                        $identity->originUuid,
                        $driveQueueSettings->getHandleDeadlineSeconds($queueName),
                        true,
                        $driveTenantAdmission?->admissionId
                    );
                    if ($attachResult === DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED) {
                        // the admission's deadline passed before the attach: this consumer no longer holds the tenant's
                        // slot, so the row goes back unhandled (no delivery counted) and no lease is written
                        $this->driveDoctrineConnection->releaseFetchedRow($messageId, $deliveryCount);
                        $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
                        $this->noteExpiredAttach($driveTenantAdmission);
                        $this->logIssue(DriveQueueControlException::withMessage('A row was fetched after its fetch admission expired; it was released unhandled'), ['queue' => $queueName, 'tenant' => (string)$driveTenantAdmission?->tenantId]);
                        return [];
                    }
                    if ($attachResult === DriveControlStoreService::ATTACH_RESULT_HELD_BY_LIVE_LEASE) {
                        // another live lease holds the uuid: the row stays as fetched (back after redeliver_timeout,
                        // checked again: REPLAYED once the holder completed, run once more if it failed), never refused
                        $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
                        return [];
                    }
                    $refusal = $attachResult === DriveControlStoreService::ATTACH_RESULT_ATTACHED ? null : DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_REPLAYED, $identity->uuid . ' was handled before');
                    if ($refusal === null) {
                        $driveQueueConsumerService->setCurrentLeaseId($driveQueueLease->leaseId);
                        // a redelivery after a death: the handler may find work its dead predecessor left half done
                        $driveQueueConsumerService->setCurrentJobDeathCount($this->lastCheckedJobDeathCount);
                    }
                }
                if ($refusal?->reasonCode === DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH) {
                    // quarantined with its uuid and no ledger entry: after a fix, a retry naming it runs it once more
                    // (recorded from the identity decoded here, in memory, not from the moved row; a failure to
                    // record it throws: the row is released, never moved without its entry)
                    $this->recordFailure(DriveQueueFailure::create($identity->uuid, $identity->originUuid, $queueName, $refusal->reasonCode, DriveControlStoreService::RETRY_SCOPE_BY_ID));
                }
            } catch (Throwable $throwable) {
                // fail closed: the checks could not run, so the row goes back unhandled with its delivery count as
                // before this fetch, and this consumer fetches nothing for AVAILABILITY_RECHECK_SECONDS (never the same
                // row again and again while its admission cannot be written)
                $this->getDriveControlStoreService()->markUnavailableAfterFailure($throwable);
                $this->driveDoctrineConnection->releaseFetchedRow($messageId, $deliveryCount);
                if ($isAttachAttempted && !$driveQueueLease->hasMessage()) {
                    // an attach whose commit answer was lost may have written the lease: closed before the next fetch
                    $driveQueueConsumerService->rememberPossiblyWrittenLeaseId($driveQueueLease->leaseId);
                }
                $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
                $this->logControlFailure('checking a fetched row; the row was released unhandled', $throwable);
                return [];
            }
            if ($refusal !== null) {
                $this->refuseRow($messageId, $headers, $refusal, $driveQueueLease);
                return [];
            }
        }
        if (!$isFailedQueue && $this->isDeliveryLimitExceeded($deliveryCount)) {
            // the 1.0.3 counter stays as a second line (it alone guards the queue without the control store)
            $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
            try {
                $this->moveToFailedQueue($envelope, $messageId, $deliveryCount);
            } catch (Throwable $throwable) {
                // fail closed: no move without the failure's entry; the row goes back unhandled (its count as before
                // this fetch: the next fetch passes the limit again and retries the move)
                $this->getDriveControlStoreService()->markUnavailableAfterFailure($throwable);
                $this->driveDoctrineConnection->releaseFetchedRow($messageId, $deliveryCount);
                $this->logControlFailure('recording the failure of a row past the delivery limit; the row was released, not moved', $throwable);
            }
            return [];
        }
        if (!$isFailedQueue && $envelope->last(SentToFailureTransportStamp::class) !== null) {
            // a failed job moved back by app:drive:queue:retry-failed carries its failure stamps under the MAC; the
            // worker gets it without them (else a second failure would skip the failure transport and drop the job)
            $envelope = $envelope->withoutAll(...self::FAILURE_STAMP_CLASSES);
        }
        return [$envelope
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(
                new DoctrineReceivedStamp($messageId),
                new TransportMessageIdStamp($messageId),
                new DriveDeliveryCountStamp($deliveryCount),
                new DriveQueueReceiptStamp(
                    $queueName,
                    $messageId,
                    $driveQueueLease?->leaseId,
                    $identity?->uuid ?? '',
                    $identity?->originUuid ?? '',
                    DriveTenantContextService::instance()->getActiveTenant()?->id
                )
            )];
    }

    /**
     * Sends like Symfony's transport; while a job is in hand only under its live lease (lease fencing,
     * {@see DriveQueueConsumerService::assertCurrentLeaseIsLive()}). A drive job that Symfony's failure listener sends to the failed queue (a handler
     * that failed its retries) keeps its identity ({@see DriveQueueSerializer::encodeKeepingIdentity()}): the failed
     * row carries the uuid that failed, and a reject writes no ledger entry for it, so it may run once more. Its
     * failure is recorded from the bytes encoded here, in memory, before they are written; the queue table is never
     * read back for it (a writer of the table could have put another signed row there). A failure that cannot be
     * recorded throws: nothing is written to `drive_failed`, the worker ends, and the original row comes back after
     * `redeliver_timeout`.
     *
     * @throws Throwable the control store did not record the failure, or the job's lease is no longer live
     */
    public function send(Envelope $envelope): Envelope
    {
        $this->bindToActiveTenant();
        $sentEnvelope = $this->sendToActiveScope($envelope);
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode() && $this->driveDoctrineConnection->getQueueName() !== $this->failedQueueName) {
            $delayMilliseconds = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;
            // the hint only once the row is visible: raised inside the sender's transaction, a poll before its commit
            // would find no row and lower the hint again, and the job would wait for the prober's next round
            /** @var DriveAfterCommitService $driveAfterCommitService */
            $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
            // the sender's tenant, named: the hint never depends on what is active when the commit runs it
            $senderTenantId = $driveTenantContextService->requireActiveTenant()->id;
            $driveAfterCommitService->runAfterCommit(
                fn (string $queueName, int $availableAt) => $this->noteTenantQueueQuietly(
                    fn () => $this->getDriveControlStoreService()->noteTenantQueueWork($queueName, $availableAt, $senderTenantId),
                    $senderTenantId,
                    DriveControlStoreService::BOOKKEEPING_HINT_WORK
                ),
                $this->driveDoctrineConnection->getQueueName(),
                time() + intdiv(max(0, $delayMilliseconds), 1000)
            );
        }
        return $sentEnvelope;
    }

    protected function sendToActiveScope(Envelope $envelope): Envelope
    {
        // lease fencing: while a job is in hand, every send (a follow-up job, Symfony's retry, the failure transport's
        // copy) needs the job's lease still live; a superseded job sends nothing (a no-op outside a job)
        $this->getDriveQueueConsumerService()->assertCurrentLeaseIsLive('a send to ' . $this->driveDoctrineConnection->getQueueName());
        if ($this->driveDoctrineConnection->getQueueName() !== $this->failedQueueName || $envelope->last(SentToFailureTransportStamp::class) === null
            || !$this->driveSerializer instanceof DriveQueueSerializer
            || !DriveQueueJsonCodec::isQueueMessageClass($envelope->getMessage()::class)) {
            return parent::send($envelope);
        }
        $encodedFailedEnvelope = $this->driveSerializer->encodeKeepingIdentity($envelope);
        $this->recordFailureOfEncodedEnvelope($encodedFailedEnvelope, null, DriveControlStoreService::FAILURE_REASON_HANDLER_FAILED);
        try {
            $failedQueueRowId = $this->driveDoctrineConnection->send((string)$encodedFailedEnvelope['body'], $encodedFailedEnvelope['headers'] ?? [], $envelope->last(DelayStamp::class)?->getDelay() ?? 0);
        } catch (DBALException $dbalException) {
            throw new TransportException($dbalException->getMessage(), 0, $dbalException);
        }
        return $envelope->with(new TransportMessageIdStamp($failedQueueRowId));
    }

    /**
     * Records the failure of a failed envelope this consumer encoded (in memory, never re-read from the table) under
     * its uuid; the queue is `$queueName` or the one the envelope names
     * ({@see DriveQueueJsonCodec::findQueueOfFailedEnvelope()}).
     *
     * @param array<string, mixed> $encodedFailedEnvelope the serializer's `body` and `headers` (internal helper input)
     */
    protected function recordFailureOfEncodedEnvelope(array $encodedFailedEnvelope, ?string $queueName, string $reason): void
    {
        $failedEnvelope = $this->driveSerializer->decode($encodedFailedEnvelope);
        $identity = $failedEnvelope->last(DriveMessageIdentityStamp::class);
        $targetQueueName = $queueName ?? DriveQueueJsonCodec::findQueueOfFailedEnvelope($failedEnvelope);
        if (!$identity instanceof DriveMessageIdentityStamp || $targetQueueName === null) {
            throw DriveQueueControlException::withMessage('A failed drive job without an identity or a queue: its failure cannot be recorded');
        }
        $this->recordFailure(DriveQueueFailure::create($identity->uuid, $identity->originUuid, $targetQueueName, $reason, DriveControlStoreService::RETRY_SCOPE_ANY));
    }

    /**
     * Records a failure before its row is moved to `drive_failed`; throws when the control store does not record it,
     * so the caller moves nothing (fail closed: a moved row without its entry could never be retried)
     *
     * @throws Throwable
     */
    protected function recordFailure(DriveQueueFailure $driveQueueFailure): void
    {
        try {
            $this->getDriveControlStoreService()->recordFailure($driveQueueFailure);
        } catch (Throwable $throwable) {
            $this->getDriveControlStoreService()->resetConnection();
            $this->logControlFailure('recording the failure of ' . $driveQueueFailure->failedUuid . '; the row is not moved to ' . $this->failedQueueName, $throwable);
            throw $throwable;
        }
    }

    /** Logs once per transport that `drive_failed` was asked for jobs: it is never consumed */
    protected function logFailedQueueConsumeRefusedOnce(): void
    {
        if ($this->isFailedQueueConsumeRefusalLogged) {
            return;
        }
        $this->isFailedQueueConsumeRefusalLogged = true;
        $this->logIssue(
            DriveQueueControlException::withMessage($this->failedQueueName . ' is never consumed: a failed drive job goes back with app:drive:queue:retry-failed'),
            ['queue' => $this->failedQueueName]
        );
    }

    /**
     * The terminal identity first, then the row: the lease is closed and the uuid written into the replay ledger
     * ({@see recordTerminalOutcome()}) before the row is deleted. A control store that fails there throws and the row
     * stays (redelivered after the redeliver timeout: at least once, never a deleted row without its ledger entry);
     * a failure after the delete loses nothing.
     *
     * @throws Throwable the control store failed: the row is not deleted
     */
    public function ack(Envelope $envelope): void
    {
        $this->runUnderReceiptTenant($envelope, function () use ($envelope): void {
            $this->attributeSettlementTo($envelope, true);
            $this->recordTerminalOutcome($envelope, DriveQueueLease::OUTCOME_ACKED);
            $this->attributeSettlementTo($envelope, false);
            $this->deleteHandledRow($envelope, true);
        });
    }

    /**
     * Like {@see ack()}: the outcome before the row is deleted, but no ledger entry (a failed job may run once more).
     *
     * @throws Throwable
     */
    public function reject(Envelope $envelope): void
    {
        if ($this->driveDoctrineConnection->getQueueName() === $this->failedQueueName && $envelope->last(DriveQueueReceiptStamp::class) === null
            && DriveQueueJsonCodec::isQueueMessageClass($envelope->getMessage()::class)) {
            // messenger:failed:remove would delete the row and leave its uuid without a ledger entry (a saved copy could
            // still run): app:drive:queue:discard-failed writes it first
            throw DriveFailedQueueCommandRefusedException::forCommand('messenger:failed:remove', DriveQueueDiscardFailed::COMMAND_NAME);
        }
        $this->runUnderReceiptTenant($envelope, function () use ($envelope): void {
            $this->attributeSettlementTo($envelope, true);
            $this->recordTerminalOutcome($envelope, DriveQueueLease::OUTCOME_REJECTED);
            $this->attributeSettlementTo($envelope, false);
            $this->deleteHandledRow($envelope, false);
        });
    }

    /**
     * The rows of this queue for `messenger:failed:show` / `retry`: a row that does not decode (a refused one, a 1.0.x
     * one) is skipped and kept, never deleted (Symfony's receiver deletes an undecodable row).
     *
     * @return iterable<Envelope>
     */
    /** Multi-tenant: the rows of the active tenant's queue (without a tenant it fails closed) */
    public function getMessageCount(): int
    {
        $this->bindToActiveTenant();
        return parent::getMessageCount();
    }

    /** Multi-tenant: the job table of the active tenant's database */
    public function setup(): void
    {
        $this->bindToActiveTenant();
        parent::setup();
    }

    /** Multi-tenant: the row of the active tenant (a job keeps its tenant active while it runs) */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->bindToActiveTenant();
        parent::keepalive($envelope, $seconds);
    }

    public function all(?int $limit = null): iterable
    {
        $this->bindToActiveTenant();
        foreach ($this->driveDoctrineConnection->findRawRows($limit) as $row) {
            $envelope = $this->decodeListedRow($row);
            if ($envelope !== null) {
                yield $envelope;
            }
        }
    }

    public function find(mixed $id): ?Envelope
    {
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return null;
        }
        $this->bindToActiveTenant();
        $rows = $this->driveDoctrineConnection->findRawRows(1, (string)$id);
        return $rows !== [] ? $this->decodeListedRow($rows[0]) : null;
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
     * Why a decoded row must not be handled, by the control store: its uuid handled before or the row too old
     * (REPLAYED), its job dead too often (REPEATED_WORKER_DEATH); null = handle it.
     */
    protected function findControlRefusal(DriveMessageIdentityStamp $identity, string $queueName, DriveQueueSettings $driveQueueSettings): ?DriveQueueRowRefusedException
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        $this->lastCheckedJobDeathCount = 0;
        // a failed job keeps its uuid and its send time: a retry of its recorded failure exempts exactly that uuid from
        // the age limit for maxMessageAgeSeconds from the retry, until it completes (the ledger refuses every copy then)
        if ($identity->sentAt < time() - $driveQueueSettings->maxMessageAgeSeconds && !$driveControlStoreService->hasAgeExemption($identity->uuid, $driveQueueSettings->maxMessageAgeSeconds)) {
            return DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_REPLAYED, 'sent ' . (time() - $identity->sentAt) . ' s ago, older than queue.maxMessageAgeSeconds');
        }
        if ($driveControlStoreService->isReplayed($identity->uuid)) {
            return DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_REPLAYED, $identity->uuid . ' was handled before');
        }
        $deathCount = $driveControlStoreService->countDeaths($queueName, $identity->originUuid);
        $this->lastCheckedJobDeathCount = $deathCount;
        if ($deathCount >= $driveQueueSettings->maxDeathsPerJob) {
            return DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_REPEATED_WORKER_DEATH, "the job {$identity->originUuid} took a consumer down {$deathCount} times");
        }
        return null;
    }

    /**
     * @param array<string, mixed> $headers
     */
    protected function refuseRow(string $messageId, array $headers, DriveQueueRowRefusedException $driveQueueRowRefusedException, ?DriveQueueLease $driveQueueLease): void
    {
        $this->driveDoctrineConnection->moveRawToFailedQueue($messageId, $headers, $driveQueueRowRefusedException->reasonCode);
        $this->closeLeaseQuietly($driveQueueLease, DriveQueueLease::OUTCOME_RELEASED);
        $this->logRefusedRow($driveQueueRowRefusedException, $messageId);
    }

    protected function claimLease(DriveQueueConsumerService $driveQueueConsumerService, string $queueName, DriveQueueSettings $driveQueueSettings): ?DriveQueueLease
    {
        $driveControlStoreService = $this->getDriveControlStoreService();
        try {
            if (!$driveControlStoreService->isAvailable()) {
                return null;
            }
            $driveQueueConsumerService->recordPredecessorDeathsOnce($driveControlStoreService);
            // a lease an attach may have written before its commit answer was lost: closed first (throws when it cannot)
            $driveQueueConsumerService->closePossiblyWrittenLeases($driveControlStoreService);
            return $driveControlStoreService->claimLease($driveQueueConsumerService->getConsumerId(), $queueName, $driveQueueSettings->fetchDeadlineSeconds);
        } catch (Throwable $throwable) {
            // the store went away before the fetch (pending control events, predecessor deaths, a possibly written
            // lease): nothing is fetched (fail closed) until the next availability check
            $driveControlStoreService->markUnavailableAfterFailure($throwable);
            $this->logControlFailure('preparing a fetch (pending control events, predecessor deaths, a possibly written lease)', $throwable);
            return null;
        }
    }

    /**
     * Closes the envelope's lease with `$outcome` (an ack also writes its uuid into the replay ledger, one transaction
     * of the control store), before the row is deleted.
     *
     * @throws Throwable the control store failed: logged, rethrown, the row stays
     */
    protected function recordTerminalOutcome(Envelope $envelope, string $outcome): void
    {
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        if (!$driveQueueReceiptStamp instanceof DriveQueueReceiptStamp || $driveQueueReceiptStamp->leaseId === null) {
            $this->getDriveQueueConsumerService()->setCurrentLeaseId(null);
            return;
        }
        try {
            $this->getDriveControlStoreService()->closeLease(
                $driveQueueReceiptStamp->leaseId,
                $outcome,
                $driveQueueReceiptStamp->messageUuid !== '' ? $driveQueueReceiptStamp->messageUuid : null
            );
        } catch (DriveQueueLeaseLostException $driveQueueLeaseLostException) {
            // fencing: a superseded job records no outcome and deletes no row (the live holder's now)
            $this->getDriveQueueConsumerService()->setCurrentLeaseId(null);
            $this->logIssue($driveQueueLeaseLostException, ['queue' => $this->driveDoctrineConnection->getQueueName(), 'messageId' => $driveQueueReceiptStamp->messageId]);
            throw $driveQueueLeaseLostException;
        } catch (Throwable $throwable) {
            // the row stays: redelivered after the redeliver timeout; this consumer's open lease counts once as a
            // death of the job (the successor or the reaper closes it)
            $this->getDriveControlStoreService()->resetConnection();
            $this->logControlFailure('recording the ' . $outcome . ' outcome before deleting the row; the row is kept', $throwable);
            throw $throwable;
        }
        $this->getDriveQueueConsumerService()->setCurrentLeaseId(null);
    }

    /**
     * Tells the supervisor whose time the ack or reject spends now (the lease is named either way): the outcome on the
     * control store is the platform's (`$isPlatformTime`: a kill there closes the lease ACK_KILLED and counts for no
     * tenant), the delete of the row in the tenant's database the tenant's (a kill counts for its breaker). Each report
     * starts the ack deadline anew.
     */
    protected function attributeSettlementTo(Envelope $envelope, bool $isPlatformTime): void
    {
        $driveQueueReceiptStamp = $envelope->last(DriveQueueReceiptStamp::class);
        if (!$driveQueueReceiptStamp instanceof DriveQueueReceiptStamp || $driveQueueReceiptStamp->leaseId === null) {
            return;
        }
        $this->getDriveQueueConsumerService()->reportPhase(
            DriveQueueConsumerService::PHASE_ACK,
            $driveQueueReceiptStamp->queueName,
            $driveQueueReceiptStamp->leaseId,
            $this->getDriveQueueSettings()->ackDeadlineSeconds,
            $isPlatformTime
        );
    }

    /** Deletes the handled row (Symfony's ack / reject), after {@see recordTerminalOutcome()} */
    protected function deleteHandledRow(Envelope $envelope, bool $isAcknowledged): void
    {
        if ($isAcknowledged) {
            parent::ack($envelope);
        } else {
            parent::reject($envelope);
        }
    }

    /**
     * Closes a lease that will not be acked or rejected. A lease without a message was never written (it exists in
     * memory only until a row is attached): nothing goes to the store. (An attach that failed after it may have
     * committed is closed before the next fetch: {@see DriveQueueConsumerService::rememberPossiblyWrittenLeaseId()}.)
     */
    protected function closeLeaseQuietly(?DriveQueueLease $driveQueueLease, string $outcome): void
    {
        $this->getDriveQueueConsumerService()->setCurrentLeaseId(null);
        if ($driveQueueLease === null || !$driveQueueLease->hasMessage()) {
            return;
        }
        try {
            $this->getDriveControlStoreService()->closeLease($driveQueueLease->leaseId, $outcome);
        } catch (Throwable $throwable) {
            $this->getDriveControlStoreService()->resetConnection();
            $this->logControlFailure('closing a lease', $throwable);
        }
    }

    /**
     * @param array<string, mixed> $row a raw row with decoded headers
     */
    protected function decodeListedRow(array $row): ?Envelope
    {
        try {
            $envelope = $this->driveSerializer->decode(['body' => (string)($row['body'] ?? ''), 'headers' => $row['headers']]);
        } catch (DriveQueueRowRefusedException) {
            return null;
        }
        return $envelope
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(new DoctrineReceivedStamp((string)$row['id']), new TransportMessageIdStamp((string)$row['id']));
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
        // the failed row keeps the uuid that was not handled (no ledger entry: it may run once more after a retry)
        $encodedFailedEnvelope = $this->driveSerializer instanceof DriveQueueSerializer
            ? $this->driveSerializer->encodeKeepingIdentity($failedEnvelope)
            : $this->driveSerializer->encode($failedEnvelope);
        if (DriveQueueJsonCodec::isQueueMessageClass($envelope->getMessage()::class)) {
            // fail closed: a drive job is moved only with its failure recorded (throws otherwise; the caller releases)
            $this->recordFailureOfEncodedEnvelope($encodedFailedEnvelope, $queueName, DriveControlStoreService::FAILURE_REASON_DELIVERY_LIMIT);
        }
        $this->driveDoctrineConnection->moveToQueue($messageId, $encodedFailedEnvelope, $this->failedQueueName);
        $this->logIssue($driveMessageDeliveryLimitExceededException, [
            'messageClass' => $driveMessageDeliveryLimitExceededException->messageClass,
            'queue' => $driveMessageDeliveryLimitExceededException->queueName,
            'messageId' => $messageId,
            'deliveryCount' => $driveMessageDeliveryLimitExceededException->deliveryCount,
            'maxDeliveries' => $this->maxDeliveries,
        ]);
    }

    protected function logRefusedRow(DriveQueueRowRefusedException $driveQueueRowRefusedException, string $messageId): void
    {
        $this->logIssue($driveQueueRowRefusedException, [
            'reasonCode' => $driveQueueRowRefusedException->reasonCode,
            'queue' => $this->driveDoctrineConnection->getQueueName(),
            'messageId' => $messageId,
        ]);
    }

    protected function logControlFailure(string $operation, Throwable $throwable): void
    {
        $this->logIssue(DriveQueueControlException::withMessage(sprintf('The control store failed while %s (%s: %s)', $operation, $throwable::class, $throwable->getMessage())), [
            'queue' => $this->driveDoctrineConnection->getQueueName(),
        ]);
    }

    /**
     * @param array<string, int|string|null> $context
     */
    protected function logIssue(Throwable $throwable, array $context): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($throwable, LogLevel::ERROR, $context + [
                'transport' => $this->transportName,
                'failedQueue' => $this->failedQueueName,
            ], false, IssuesLogService::LOG_MESSAGE_SECTION_MESSENGER);
        } catch (Throwable) {
            // the row is where it belongs already; a log that cannot be written never takes the worker down
        }
    }

    protected function getDriveQueueSettings(): DriveQueueSettings
    {
        return $this->driveQueueSettings ??= DriveQueueSettings::fromConfig();
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }

    protected function getDriveQueueConsumerService(): DriveQueueConsumerService
    {
        /** @var DriveQueueConsumerService $driveQueueConsumerService */
        $driveQueueConsumerService = DDDService::instance()->getService(DriveQueueConsumerService::class);
        return $driveQueueConsumerService;
    }
}

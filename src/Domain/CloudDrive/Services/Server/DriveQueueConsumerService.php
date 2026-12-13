<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueControlEventFile;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueControlException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueLeaseLostException;
use Throwable;

/**
 * The consumer side of a supervised drive queue consumer (docs/operations.md › Job queue): its consumer id (the
 * supervisor's, stable across restarts of the child; a process of its own without a supervisor), the phase it reports
 * to its supervisor through a pipe, and its scratch directory, emptied after every job.
 *
 * The supervisor (`app:drive:queue:supervise`) passes three values in the child's environment: {@see CONSUMER_ID_ENV},
 * {@see PHASE_DESCRIPTOR_ENV} (the descriptor of the phase pipe) and {@see SCRATCH_DIRECTORY_ENV} (also the child's
 * TMPDIR). A `messenger:consume` started without a supervisor reports no phase and has no deadlines.
 */
class DriveQueueConsumerService extends Service
{
    public const string CONSUMER_ID_ENV = 'APP_DRIVE_QUEUE_CONSUMER_ID';

    public const string PHASE_DESCRIPTOR_ENV = 'APP_DRIVE_QUEUE_PHASE_FD';

    public const string SCRATCH_DIRECTORY_ENV = 'APP_DRIVE_QUEUE_SCRATCH_DIR';

    /** Before and during a fetch */
    public const string PHASE_FETCH = 'FETCH';

    /** A handler runs */
    public const string PHASE_HANDLE = 'HANDLE';

    /** Ack or reject (and the retry's send) */
    public const string PHASE_ACK = 'ACK';

    /** The worker sleeps between polls */
    public const string PHASE_IDLE = 'IDLE';

    public const array PHASES = [self::PHASE_FETCH, self::PHASE_HANDLE, self::PHASE_ACK, self::PHASE_IDLE];

    /**
     * The first word of a job line on the phase pipe (`JOB <message class> <subject>`, {@see reportJobSubject()}): the
     * supervisor names the job in its death log line
     */
    public const string JOB_LINE_MARK = 'JOB';

    /** The longest subject of a job line (ids only, never names) */
    public const int MAX_JOB_SUBJECT_LENGTH = 200;

    /** @var resource|false|null */
    protected mixed $phaseStream = null;

    protected bool $arePredecessorDeathsRecorded = false;

    /** The lease of the job in hand (from the transport's fetch until its ack) */
    protected ?string $currentLeaseId = null;

    /**
     * How often the job in hand (its `originUuid`) took a consumer down before this delivery, as the transport counted
     * at the attach (0 for a first delivery); reset with every lease
     */
    protected int $currentJobDeathCount = 0;

    /** @var string[] Leases an attach may have written before its commit answer was lost; closed before the next fetch */
    protected array $possiblyWrittenLeaseIds = [];

    public function getConsumerId(): string
    {
        $consumerId = (string)(getenv(self::CONSUMER_ID_ENV) ?: '');
        if ($consumerId !== '' && preg_match('/^[A-Za-z0-9_.:\-]{1,200}$/', $consumerId) === 1) {
            return $consumerId;
        }
        return (gethostname() ?: 'host') . ':' . getmypid();
    }

    public function isSupervised(): bool
    {
        return (string)(getenv(self::CONSUMER_ID_ENV) ?: '') !== '' && $this->getPhaseStream() !== null;
    }

    /**
     * Tells the supervisor the phase and its deadline: one line `<phase> <queue> <leaseId|-> <deadline unix seconds>`,
     * `P` appended when the time is the platform's ({@see DriveQueuePhaseReport}).
     * Without a supervisor nothing happens; a broken pipe is ignored (the supervisor is gone, the child ends anyway).
     */
    public function reportPhase(string $phase, string $queueName, ?string $leaseId, int $deadlineSeconds, bool $isPlatformTime = false): void
    {
        $phaseStream = $this->getPhaseStream();
        if ($phaseStream === null) {
            return;
        }
        $line = DriveQueuePhaseReport::create($phase, $queueName !== '' ? $queueName : null, $leaseId, time() + max(1, $deadlineSeconds), $isPlatformTime)->toLine();
        try {
            @fwrite($phaseStream, $line);
            @fflush($phaseStream);
        } catch (Throwable) {
        }
    }

    public function setCurrentLeaseId(?string $leaseId): void
    {
        $this->currentLeaseId = $leaseId;
        $this->currentJobDeathCount = 0;
    }

    /** Sets the deaths of the job in hand before this delivery (the transport, after the attach) */
    public function setCurrentJobDeathCount(int $deathCount): void
    {
        $this->currentJobDeathCount = max(0, $deathCount);
    }

    /**
     * How often the job in hand took a consumer down before this delivery (0: a first delivery, or no job in hand). A
     * handler whose work a dead process left half done (rows it claimed) can tell a redelivery after a death by it.
     */
    public function getCurrentJobDeathCount(): int
    {
        return $this->currentLeaseId !== null ? $this->currentJobDeathCount : 0;
    }

    /**
     * Tells the supervisor which job the child is about to handle: one line `JOB <short message class> <subject>`
     * after the HANDLE phase, so a death the supervisor sees names the job (the subject holds ids only, e.g.
     * `driveBlobId=42`; `-` without one). Without a supervisor nothing happens.
     */
    public function reportJobSubject(string $messageClass, ?string $subject): void
    {
        $phaseStream = $this->getPhaseStream();
        if ($phaseStream === null) {
            return;
        }
        $shortClass = preg_replace('/[^A-Za-z0-9_]/', '', substr((string)strrchr('\\' . $messageClass, '\\'), 1)) ?: '-';
        $subject = preg_replace('/[^A-Za-z0-9_=,.:\-]/', '', (string)$subject) ?? '';
        $line = sprintf("%s %s %s\n", self::JOB_LINE_MARK, substr($shortClass, 0, 100), $subject !== '' ? substr($subject, 0, self::MAX_JOB_SUBJECT_LENGTH) : '-');
        try {
            @fwrite($phaseStream, $line);
            @fflush($phaseStream);
        } catch (Throwable) {
        }
    }

    public function getCurrentLeaseId(): ?string
    {
        return $this->currentLeaseId;
    }

    /**
     * **Lease fencing** (docs/operations.md › Job queue › Lease fencing): throws when the job in hand no longer holds the
     * live lease of its message (another consumer took the row over after the deadline, or the reaper closed the
     * lease), so a stale worker stops before an effectful write. A no-op outside a drive job (no current lease: a web
     * request, a command, an ingest inside the request). Called before a drive transaction commits
     * ({@see DriveTransactionsService::runInTransaction()}), before a job's work starts and before it stores its
     * result, and before every send while a job is in hand; the ack and reject are fenced in the control store's own
     * transaction ({@see DriveControlStoreService::closeLease()}). A check here and the commit after it are two
     * databases: a takeover in between is not caught here, only at the ack.
     *
     * @throws DriveQueueLeaseLostException the lease is not live
     * @throws DriveQueueControlException the control store is not available (fail closed: the write does not happen)
     */
    public function assertCurrentLeaseIsLive(string $operation): void
    {
        if ($this->currentLeaseId === null) {
            return;
        }
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        if (!$driveControlStoreService->isLeaseLive($this->currentLeaseId)) {
            throw DriveQueueLeaseLostException::forLease($this->currentLeaseId, $operation);
        }
    }

    /**
     * {@see assertCurrentLeaseIsLive()} on the container's consumer service (for code that holds no service)
     *
     * @throws DriveQueueLeaseLostException
     * @throws DriveQueueControlException
     */
    public static function assertLeaseOfCurrentJobIsLive(string $operation): void
    {
        /** @var DriveQueueConsumerService $driveQueueConsumerService */
        $driveQueueConsumerService = DDDService::instance()->getService(self::class);
        $driveQueueConsumerService->assertCurrentLeaseIsLive($operation);
    }

    /**
     * Records the deaths of the leases the previous child of this consumer left open (once per process; a supervised
     * child only: an unsupervised consumer's id is its own and its leases are reaped by app:drive:maintain). The
     * pending events of the supervisor's control event file are applied first, so a lease killed in ACK is closed
     * ACK_KILLED before deaths are counted; events that cannot be applied throw (nothing is counted or fetched).
     *
     * @throws DriveQueueControlException
     */
    public function recordPredecessorDeathsOnce(DriveControlStoreService $driveControlStoreService): void
    {
        if ($this->arePredecessorDeathsRecorded) {
            return;
        }
        if ((string)(getenv(self::CONSUMER_ID_ENV) ?: '') === '') {
            $this->arePredecessorDeathsRecorded = true;
            return;
        }
        // the supervisor's terminal events first (a kill in ACK is no death), whether or not its agent wrote them
        $scratchDirectory = $this->findScratchDirectory();
        if ($scratchDirectory !== null && !$driveControlStoreService->applyControlEventsOfFile(DriveQueueControlEventFile::forScratchDirectory($scratchDirectory))) {
            throw DriveQueueControlException::withMessage('The pending control events of consumer ' . $this->getConsumerId() . ' could not be applied: no death is counted, nothing is fetched');
        }
        $driveControlStoreService->recordDeathsOfLiveLeasesOfConsumer($this->getConsumerId());
        $this->arePredecessorDeathsRecorded = true;
    }

    /**
     * Remembers a lease whose attach failed after it may have committed (a lost commit answer): left open with its
     * message it would hold the row's uuid (HELD_BY_LIVE_LEASE on every fetch of this live consumer) and end as a death
     * of a job that never ran. {@see closePossiblyWrittenLeases()} closes it before the next fetch.
     */
    public function rememberPossiblyWrittenLeaseId(string $leaseId): void
    {
        $this->possiblyWrittenLeaseIds[$leaseId] = $leaseId;
    }

    /**
     * Closes the remembered leases RELEASED (a no-op for one that was never written); each one closed is forgotten.
     *
     * @throws Throwable the store could not close one: the caller fetches nothing, the rest stay remembered
     */
    public function closePossiblyWrittenLeases(DriveControlStoreService $driveControlStoreService): void
    {
        foreach ($this->possiblyWrittenLeaseIds as $leaseId) {
            $driveControlStoreService->closeLeaseIfWritten($leaseId, DriveQueueLease::OUTCOME_RELEASED);
            unset($this->possiblyWrittenLeaseIds[$leaseId]);
        }
    }

    /** @return string[] the leases {@see rememberPossiblyWrittenLeaseId()} keeps until they are closed */
    public function getPossiblyWrittenLeaseIds(): array
    {
        return array_values($this->possiblyWrittenLeaseIds);
    }

    /** The child's scratch directory (its TMPDIR), when a supervisor gave one */
    public function findScratchDirectory(): ?string
    {
        $scratchDirectory = (string)(getenv(self::SCRATCH_DIRECTORY_ENV) ?: '');
        return $scratchDirectory !== '' && is_dir($scratchDirectory) ? rtrim($scratchDirectory, '/') : null;
    }

    /**
     * Empties the scratch directory (after every job, before a restart): what a job or its converter left never
     * reaches the next job. Symbolic links are removed, never followed.
     */
    public function emptyScratchDirectory(): int
    {
        $scratchDirectory = $this->findScratchDirectory();
        return $scratchDirectory !== null ? static::emptyDirectory($scratchDirectory) : 0;
    }

    /** Removes everything below `$directory` (not the directory itself); returns the entries removed */
    public static function emptyDirectory(string $directory): int
    {
        $removedEntries = 0;
        foreach (@scandir($directory) ?: [] as $entryName) {
            if ($entryName === '.' || $entryName === '..') {
                continue;
            }
            $entryPath = $directory . '/' . $entryName;
            if (is_dir($entryPath) && !is_link($entryPath)) {
                @chmod($entryPath, 0700);
                $removedEntries += static::emptyDirectory($entryPath);
                if (@rmdir($entryPath)) {
                    $removedEntries++;
                }
                continue;
            }
            if (@unlink($entryPath)) {
                $removedEntries++;
            }
        }
        return $removedEntries;
    }

    /** @return resource|null */
    protected function getPhaseStream(): mixed
    {
        if ($this->phaseStream === null) {
            $descriptor = (string)(getenv(self::PHASE_DESCRIPTOR_ENV) ?: '');
            $this->phaseStream = ctype_digit($descriptor) && (int)$descriptor > 2 ? @fopen('php://fd/' . (int)$descriptor, 'w') : false;
        }
        return $this->phaseStream === false ? null : $this->phaseStream;
    }
}

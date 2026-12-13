<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The web admission of one pod (docs/operations.md › Web gateway): a file of fixed-size slot records, read and written
 * under `flock` by the `admit` FPM pool (nginx `auth_request`, before any body byte) and the main pool (bind to the
 * child's pid, release when the child is free). Kept in a file, not in APCu: APCu may expunge its whole cache, and a
 * lost record must never read as a free slot.
 *
 * - **Records.** `FREE`, `ADMITTED` (answered by `admit`, not yet bound; expires after {@see ADMISSION_TTL_SECONDS}),
 *   `READING_BODY` (a main-pool child reads the body under the progress rule below), `BOUND` (a main-pool child
 *   holds it until its last shutdown function ran) and `UNKNOWN` (a record that failed its checksum, or a missing or
 *   short file: occupied).
 * - **Body progress.** PHP's read of `php://input` blocks until its chunk is whole, so a trickle that keeps nginx's
 *   read timeout alive never returns to the child's own rate check. The reconcile measures the progress from outside:
 *   the bytes the child read from its socket (`rchar` of `/proc/<pid>/io`) since the record's checkpoint. Once
 *   {@see BODY_PROGRESS_WINDOW_SECONDS} have passed since the checkpoint, the child must have read
 *   {@see MIN_BODY_BYTES_PER_SECOND} × the elapsed seconds (at most the declared length); then the checkpoint moves
 *   to now, else the child is ended with SIGKILL (also when its progress cannot be read). The declared length gives
 *   no time: a 64 MiB body trickled byte by byte is ended after one window, like a 1 KiB one. The record is freed once
 *   the child is gone, after the spool sweep.
 * - **Reconcile** (before every admission): an `ADMITTED` record past its time is freed; a `BOUND` record whose pid is
 *   no FPM child of this pod any more is freed **after** every spool file no live process holds is deleted; an
 *   `UNKNOWN` record is freed when no live main-pool child is unaccounted for, or after {@see $staleSeconds}
 *   (`request_terminate_timeout`), again after the spool sweep. A sweep that fails (the spool directory unreadable, a
 *   file that cannot be deleted) frees no record of a child: the capacity stays held until the spool is clean.
 * - **Process identity.** A record holds its child's pid and the child's start time (field 22 of `/proc/<pid>/stat`,
 *   clock ticks since boot). A pid whose start time differs is another process (the pid was reused): it holds no
 *   record, is never judged, and is never signalled. PHP has no `pidfd`, so the start time is read again right before
 *   every signal; a record without a start time is never signalled.
 * - **Start.** {@see initialize()} (the entrypoint, before FPM starts, so no request is in flight) deletes every file
 *   of the spool and checks the spool is empty before it writes the free records; else it throws and the container
 *   does not start: what a crashed container left there is never outside the accounting of the slots.
 * - **Writes are checked** ({@see writeRecordsInPlace()}): every byte written (a short write continued), flushed and
 *   the file cut to its records; any step that fails throws {@see DriveAdmissionUnavailableException}, so an admission
 *   or bind whose record did not reach the file is never answered as done.
 * - **Size.** `slotCount` records = `pm.max_children` − 2 of the main pool: two children always stay for the probes.
 * - **Call classes.** A caller names its call `interactive` (a person waits: tiles, previews, lists) or `background` (a
 *   worker, an agent's tool run) in `X-Drive-Call-Class` ({@see CALL_CLASS_HEADER}; none or another value:
 *   interactive). Each class keeps a reserve the other class cannot take ({@see $interactiveReservedSlots},
 *   {@see $backgroundReservedSlots}, FastCGI parameters `DRIVE_SLOT_RESERVED_INTERACTIVE` /
 *   `DRIVE_SLOT_RESERVED_BACKGROUND`, default {@see DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS} each): a wave of tool runs
 *   never starves the person's reads, and a screen full of tiles never starves the tool runs
 *   ({@see isWithinCallClassReserve()}). A reserve is at most half of the slots but one.
 * - **Preview lane.** A delivery read sent with `X-Drive-Call-Class: preview` ({@see CALL_CLASS_PREVIEW}: thumbnails,
 *   tiles, previews and small content reads of a folder page) is routed by nginx to a lane of its own: its own slot
 *   file ({@see DEFAULT_PREVIEW_PATH}, {@see DEFAULT_PREVIEW_SLOT_COUNT} slots, FastCGI parameter
 *   `DRIVE_SLOT_LANE` = {@see LANE_PREVIEW}) and its own FPM pool `preview` ({@see PREVIEW_POOL_PROCESS_NAME},
 *   {@see PREVIEW_POOL_CHILDREN} children: a slot here is a read admitted, not a child; the reads beyond the children
 *   wait in the pool's queue, a GET has no body to hold), so a
 *   page of tiles never takes the interactive or background slots, and the reserves of those classes do not apply
 *   to it. Multi-tenant: one tenant holds at most {@see PREVIEW_LANE_TENANT_SHARE_PERCENT} % of the lane's slots.
 *   Every other path ignores `preview` (interactive), so a client that does not send it is served as before.
 *
 * Plain PHP: no container, no settings (the admit pool runs no kernel). Path, slot count and spool directory come from
 * the FastCGI parameters of the shipped nginx configuration.
 */
#[Exclude]
class DriveAdmissionSlotFile
{
    public const string STATE_FREE = 'F';

    public const string STATE_ADMITTED = 'A';

    public const string STATE_BOUND = 'B';

    public const string STATE_READING_BODY = 'R';

    /** Not a stored state: a record that failed its checksum, or is missing from a short file */
    public const string STATE_UNKNOWN = 'U';

    /** Seconds between the admit answer and the bind (the kernel boot runs in between) */
    public const int ADMISSION_TTL_SECONDS = 10;

    /** state (1), pid (4), since (8), admission id (32), tenant (40, the longest tenant id), declared length (8), checkpoint at (8), checkpoint bytes (8), process start time (8), call class (1), crc32 (4) */
    public const int RECORD_BYTES = 122;

    public const string RECORD_FORMAT = 'a1Na8a32a40a8a8a8a8a1';

    /** The request header that names the class of a call: {@see CALL_CLASS_INTERACTIVE} or {@see CALL_CLASS_BACKGROUND} */
    public const string CALL_CLASS_HEADER = 'X-Drive-Call-Class';

    /** A person waits for the call (the default of a call that names no class) */
    public const string CALL_CLASS_INTERACTIVE = 'interactive';

    /** A worker, a command or an agent's tool run makes the call */
    public const string CALL_CLASS_BACKGROUND = 'background';

    /** A read of a folder page (a derivative or a small content read): the preview lane, see the class comment */
    public const string CALL_CLASS_PREVIEW = 'preview';

    /** FastCGI parameter: the lane of the slot file ({@see LANE_MAIN} or {@see LANE_PREVIEW}) */
    public const string LANE_PARAMETER = 'DRIVE_SLOT_LANE';

    public const string LANE_MAIN = 'main';

    public const string LANE_PREVIEW = 'preview';

    /** The process name of a preview-pool child (`php-fpm: pool preview`) */
    public const string PREVIEW_POOL_PROCESS_NAME = 'php-fpm: pool preview';

    public const string DEFAULT_PREVIEW_PATH = '/tmp/clouddrive-gateway/preview-slots';

    /**
     * The preview reads admitted at once: two folder pages of tiles; the shipped pool `preview` serves them with 24
     * children ({@see PREVIEW_POOL_CHILDREN}), the rest wait a moment in the pool's queue instead of being refused
     */
    public const int DEFAULT_PREVIEW_SLOT_COUNT = 64;

    /** `pm.max_children` of the shipped pool `preview` */
    public const int PREVIEW_POOL_CHILDREN = 24;

    /** Multi-tenant: the share of the preview lane one tenant may hold */
    public const int PREVIEW_LANE_TENANT_SHARE_PERCENT = 75;

    /** The slots each call class keeps for itself when the FastCGI parameters name none */
    public const int DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS = 3;

    public const string RESERVED_INTERACTIVE_PARAMETER = 'DRIVE_SLOT_RESERVED_INTERACTIVE';

    public const string RESERVED_BACKGROUND_PARAMETER = 'DRIVE_SLOT_RESERVED_BACKGROUND';

    /** The minimum rate of a body: bytes the reading child must have read per second since its checkpoint */
    public const int MIN_BODY_BYTES_PER_SECOND = 64 * 1024;

    /** Seconds after a checkpoint before the progress of a body is judged */
    public const int BODY_PROGRESS_WINDOW_SECONDS = 30;

    public const string DEFAULT_TENANT_ID = 'default';

    public const string BODY_PROGRESS_WAIT = 'WAIT';

    public const string BODY_PROGRESS_CHECKPOINT = 'CHECKPOINT';

    public const string BODY_PROGRESS_TOO_SLOW = 'TOO_SLOW';

    /** The process name of a main-pool child (`php-fpm: pool www`) */
    public const string MAIN_POOL_PROCESS_NAME = 'php-fpm: pool www';

    public function __construct(
        public readonly string $path,
        public readonly int $slotCount,
        public readonly ?string $spoolDirectory = null,
        public readonly int $staleSeconds = 900,
        public readonly string $procRoot = '/proc',
        public readonly int $interactiveReservedSlots = 0,
        public readonly int $backgroundReservedSlots = 0,
        public readonly string $lane = self::LANE_MAIN
    ) {
    }

    /** Whether this is the slot file of the preview lane */
    public function isPreviewLane(): bool
    {
        return $this->lane === self::LANE_PREVIEW;
    }

    /** The class of a call on this slot file: every call of the preview lane is {@see CALL_CLASS_PREVIEW}, else {@see normalizeCallClass()} */
    public function findCallClassOfHeaderValue(?string $headerValue): string
    {
        return $this->isPreviewLane() ? self::CALL_CLASS_PREVIEW : static::normalizeCallClass($headerValue);
    }

    /** The process name of the FPM children this slot file counts */
    public function getPoolProcessName(): string
    {
        return $this->isPreviewLane() ? self::PREVIEW_POOL_PROCESS_NAME : self::MAIN_POOL_PROCESS_NAME;
    }

    /**
     * Whether one more slot for `$callClass` of `$tenantId` keeps the rules of this slot file: the main lane the tenant
     * shares ({@see isWithinTenantShare()}) and the call class reserves ({@see isWithinCallClassReserve()}); the
     * preview lane at most {@see PREVIEW_LANE_TENANT_SHARE_PERCENT} % of the lane's slots for one tenant
     * (multi-tenant): a slot is a read admitted, not a child; reads beyond the pool's children
     * ({@see PREVIEW_POOL_CHILDREN}) wait a moment in its queue, so the share is counted of the slots (48 of the
     * shipped 64) and the other tenants keep the rest
     */
    public function isAdmissibleCall(DriveAdmissionSlotRecords $records, string $callClass, string $tenantId, ?DriveAdmissionTenantShares $driveAdmissionTenantShares): bool
    {
        if ($this->isPreviewLane()) {
            if ($driveAdmissionTenantShares === null) {
                return true;
            }
            return ($records->countHeldByTenant()[$tenantId] ?? 0) < max(1, intdiv($this->slotCount * self::PREVIEW_LANE_TENANT_SHARE_PERCENT, 100));
        }
        return static::isWithinTenantShare($records, $tenantId, $driveAdmissionTenantShares) && $this->isWithinCallClassReserve($records, $callClass);
    }

    /** The class of a call from its header value: background only when it says so, else interactive */
    public static function normalizeCallClass(?string $headerValue): string
    {
        return strtolower(trim((string)$headerValue)) === self::CALL_CLASS_BACKGROUND ? self::CALL_CLASS_BACKGROUND : self::CALL_CLASS_INTERACTIVE;
    }

    /**
     * The class of the request whose server parameters these are (`HTTP_X_DRIVE_CALL_CLASS`; the lane of
     * `DRIVE_SLOT_LANE`: every call of the preview lane is {@see CALL_CLASS_PREVIEW})
     */
    public static function findCallClassOfServerParameters(array $serverParameters): string
    {
        if (($serverParameters[self::LANE_PARAMETER] ?? null) === self::LANE_PREVIEW) {
            return self::CALL_CLASS_PREVIEW;
        }
        $headerValue = $serverParameters['HTTP_' . strtoupper(str_replace('-', '_', self::CALL_CLASS_HEADER))] ?? null;
        return static::normalizeCallClass(is_string($headerValue) ? $headerValue : null);
    }

    /** The slots `$callClass` keeps for itself: its configured reserve, at most half of the slots but one */
    public function getReservedSlotsOfCallClass(string $callClass): int
    {
        $reservedSlots = $callClass === self::CALL_CLASS_BACKGROUND ? $this->backgroundReservedSlots : $this->interactiveReservedSlots;
        return max(0, min($reservedSlots, intdiv(max(0, $this->slotCount - 1), 2)));
    }

    /**
     * Whether one more slot for `$callClass` leaves the reserve of the other class: the free slots that remain after it
     * still cover what the other class's reserve does not hold yet
     */
    public function isWithinCallClassReserve(DriveAdmissionSlotRecords $records, string $callClass): bool
    {
        $otherCallClass = $callClass === self::CALL_CLASS_BACKGROUND ? self::CALL_CLASS_INTERACTIVE : self::CALL_CLASS_BACKGROUND;
        $unusedReserveOfOtherClass = max(0, $this->getReservedSlotsOfCallClass($otherCallClass) - $records->countHeldOfCallClass($otherCallClass));
        return $records->countInState(self::STATE_FREE) - 1 >= $unusedReserveOfOtherClass;
    }

    /** FastCGI parameter: `1` on every request that passed the admission (nginx sets it; the probes do not) */
    public const string GATEWAY_PARAMETER = 'DRIVE_GATEWAY';

    public const string ADMISSION_ID_PARAMETER = 'DRIVE_ADMISSION_ID';

    public const string SLOT_FILE_PARAMETER = 'DRIVE_SLOT_FILE';

    public const string SLOT_COUNT_PARAMETER = 'DRIVE_SLOT_COUNT';

    public const string STALE_SECONDS_PARAMETER = 'DRIVE_SLOT_STALE_SECONDS';

    public const string DEFAULT_PATH = '/tmp/clouddrive-gateway/slots';

    /** `pm.max_children` 16 of the shipped FPM configuration − 2 */
    public const int DEFAULT_SLOT_COUNT = 14;

    /**
     * The slot file the shipped nginx configuration names in its FastCGI parameters; the spool directory is PHP's
     * `upload_tmp_dir`.
     *
     * @param array<string, mixed> $serverParameters `$_SERVER` of the request (internal helper input)
     */
    public static function fromServerParameters(array $serverParameters): static
    {
        $slotCount = (int)($serverParameters[self::SLOT_COUNT_PARAMETER] ?? 0);
        $staleSeconds = (int)($serverParameters[self::STALE_SECONDS_PARAMETER] ?? 0);
        $spoolDirectory = (string)ini_get('upload_tmp_dir');
        $isPreviewLane = ($serverParameters[self::LANE_PARAMETER] ?? null) === self::LANE_PREVIEW;
        // the preview lane has no call class reserves: it holds one class
        $readReservedSlots = static fn(string $parameterName): int => $isPreviewLane ? 0 : (isset($serverParameters[$parameterName]) && is_numeric($serverParameters[$parameterName])
            ? max(0, (int)$serverParameters[$parameterName])
            : self::DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS);
        return new static(
            (string)($serverParameters[self::SLOT_FILE_PARAMETER] ?? '') !== '' ? (string)$serverParameters[self::SLOT_FILE_PARAMETER] : ($isPreviewLane ? self::DEFAULT_PREVIEW_PATH : self::DEFAULT_PATH),
            $slotCount > 0 && $slotCount <= 1024 ? $slotCount : ($isPreviewLane ? self::DEFAULT_PREVIEW_SLOT_COUNT : self::DEFAULT_SLOT_COUNT),
            $spoolDirectory !== '' ? $spoolDirectory : null,
            $staleSeconds > 0 ? $staleSeconds : 900,
            '/proc',
            $readReservedSlots(self::RESERVED_INTERACTIVE_PARAMETER),
            $readReservedSlots(self::RESERVED_BACKGROUND_PARAMETER),
            $isPreviewLane ? self::LANE_PREVIEW : self::LANE_MAIN
        );
    }

    /**
     * A fresh file of free records (the entrypoint, before FPM starts): the spool is emptied and checked first, so no
     * file a crashed container left is outside the accounting of the slots.
     *
     * @throws DriveAdmissionUnavailableException the spool cannot be emptied, or the file cannot be written (the
     *     entrypoint stops: the container does not start)
     */
    public function initialize(): void
    {
        if (!$this->emptySpoolDirectory()) {
            throw new DriveAdmissionUnavailableException('The spool directory cannot be emptied: ' . (string)$this->spoolDirectory);
        }
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        $records = '';
        for ($slotIndex = 0; $slotIndex < $this->slotCount; $slotIndex++) {
            $records .= static::packRecord(DriveAdmissionSlotRecord::free());
        }
        $temporaryPath = $this->path . '.' . getmypid();
        if (@file_put_contents($temporaryPath, $records) !== strlen($records) || !@chmod($temporaryPath, 0600) || !@rename($temporaryPath, $this->path)) {
            throw new DriveAdmissionUnavailableException('The admission slot file cannot be written: ' . $this->path);
        }
    }

    /**
     * Deletes every file and link of the spool directory and checks that none is left (start only: no request may be
     * in flight). True when there is no spool directory or it is empty of files; false when it cannot be read or a
     * file stays.
     */
    public function emptySpoolDirectory(): bool
    {
        if ($this->spoolDirectory === null || !is_dir($this->spoolDirectory)) {
            return true;
        }
        foreach ([true, false] as $isDeleting) {
            $entryNames = @scandir($this->spoolDirectory);
            if ($entryNames === false) {
                return false;
            }
            foreach ($entryNames as $entryName) {
                $entryPath = rtrim($this->spoolDirectory, '/') . '/' . $entryName;
                if ($entryName === '.' || $entryName === '..' || (!is_link($entryPath) && !is_file($entryPath))) {
                    continue;
                }
                if (!$isDeleting || !@unlink($entryPath)) {
                    return false;
                }
            }
        }
        clearstatcache();
        return true;
    }

    /**
     * Reserves a slot for an answered credential; null when none is free (the admit pool answers 429) or the file
     * cannot be opened (503).
     *
     * @throws DriveAdmissionUnavailableException the slot file cannot be opened or locked
     */
    public function admit(string $tenantId = self::DEFAULT_TENANT_ID, ?DriveAdmissionTenantShares $driveAdmissionTenantShares = null): ?string
    {
        return $this->admitCallOfClass(self::CALL_CLASS_INTERACTIVE, $tenantId, $driveAdmissionTenantShares);
    }

    /**
     * {@see admit()} for a call of `$callClass`: also within the reserve the other class keeps
     * ({@see isWithinCallClassReserve()})
     *
     * @throws DriveAdmissionUnavailableException the slot file cannot be opened or locked
     */
    public function admitCallOfClass(string $callClass, string $tenantId = self::DEFAULT_TENANT_ID, ?DriveAdmissionTenantShares $driveAdmissionTenantShares = null): ?string
    {
        $callClass = $this->isPreviewLane() ? self::CALL_CLASS_PREVIEW : static::normalizeCallClass($callClass);
        return $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($callClass, $tenantId, $driveAdmissionTenantShares): ?string {
            $this->reconcile($records);
            $freeRecord = $records->findFirstInState(self::STATE_FREE);
            if ($freeRecord === null || !$this->isAdmissibleCall($records, $callClass, $tenantId, $driveAdmissionTenantShares)) {
                return null;
            }
            $admissionId = bin2hex(random_bytes(16));
            $admittedRecord = DriveAdmissionSlotRecord::create(self::STATE_ADMITTED, 0, time(), $admissionId, $tenantId);
            $admittedRecord->callClass = $callClass;
            $records->replace($freeRecord->slotIndex, $admittedRecord);
            return $admissionId;
        });
    }

    /**
     * Multi-tenant: whether one more slot for `$tenantId` keeps the shares (docs/operations.md › Tenants › Shares): never
     * more than its burst; below its reserved share always; above it only while the free slots that remain still cover
     * the reserved shares the other tenants do not use. Without shares (single-tenant) always true.
     */
    public static function isWithinTenantShare(DriveAdmissionSlotRecords $records, string $tenantId, ?DriveAdmissionTenantShares $driveAdmissionTenantShares): bool
    {
        if ($driveAdmissionTenantShares === null) {
            return true;
        }
        $heldCountsByTenantId = $records->countHeldByTenant();
        $heldCount = $heldCountsByTenantId[$tenantId] ?? 0;
        if ($heldCount >= $driveAdmissionTenantShares->getBurstOfTenant($tenantId)) {
            return false;
        }
        if ($heldCount < $driveAdmissionTenantShares->getReservedOfTenant($tenantId)) {
            return true;
        }
        $unusedReservedOfOthers = 0;
        foreach ($driveAdmissionTenantShares->getTenantIds() as $otherTenantId) {
            if ($otherTenantId !== $tenantId) {
                $unusedReservedOfOthers += max(0, $driveAdmissionTenantShares->getReservedOfTenant($otherTenantId) - ($heldCountsByTenantId[$otherTenantId] ?? 0));
            }
        }
        return $records->countInState(self::STATE_FREE) - 1 >= $unusedReservedOfOthers;
    }

    /**
     * Binds an admission to the calling child's pid. An admission that expired (or was freed) is taken again when a
     * slot is free; false = none (the child answers 429 at once). A record the same pid still holds (its shutdown did
     * not run) is released first. With a `$declaredBodyLength` the record is READING_BODY until {@see markBodyRead()},
     * its progress checkpoint the child's read bytes now; the reconcile ends a child that does not progress.
     *
     * @throws DriveAdmissionUnavailableException
     */
    public function bind(string $admissionId, int $processId, string $tenantId = self::DEFAULT_TENANT_ID, int $declaredBodyLength = 0, ?DriveAdmissionTenantShares $driveAdmissionTenantShares = null): bool
    {
        return $this->bindCallOfClass(self::CALL_CLASS_INTERACTIVE, $admissionId, $processId, $tenantId, $declaredBodyLength, $driveAdmissionTenantShares);
    }

    /**
     * {@see bind()} for a call of `$callClass`: a fresh slot (the admission expired) only within the reserve the other
     * class keeps; the bound record keeps the class
     *
     * @throws DriveAdmissionUnavailableException
     */
    public function bindCallOfClass(string $callClass, string $admissionId, int $processId, string $tenantId = self::DEFAULT_TENANT_ID, int $declaredBodyLength = 0, ?DriveAdmissionTenantShares $driveAdmissionTenantShares = null): bool
    {
        $callClass = $this->isPreviewLane() ? self::CALL_CLASS_PREVIEW : static::normalizeCallClass($callClass);
        $checkpointBytes = $declaredBodyLength > 0 ? ($this->readProcessReadBytes($processId) ?? 0) : 0;
        $processStartTime = $this->readProcessStartTime($processId) ?? 0;
        return $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($callClass, $admissionId, $processId, $tenantId, $declaredBodyLength, $checkpointBytes, $processStartTime, $driveAdmissionTenantShares): bool {
            foreach ($records->getElements() as $record) {
                if (static::isHeldByChild($record) && $record->processId === $processId && $record->admissionId !== $admissionId) {
                    $records->replace($record->slotIndex, DriveAdmissionSlotRecord::free($record->slotIndex));
                }
            }
            $admittedRecord = $records->findByAdmissionId($admissionId);
            if ($admittedRecord !== null && $admittedRecord->tenantId !== $tenantId) {
                // an admission of another tenant is never bound for this one
                return false;
            }
            if ($admittedRecord === null || ($admittedRecord->state === self::STATE_ADMITTED && $admittedRecord->since < time() - self::ADMISSION_TTL_SECONDS)) {
                $this->reconcile($records);
                $admittedRecord = $records->findByAdmissionId($admissionId);
                if ($admittedRecord === null) {
                    // a fresh slot (the admission expired or is gone): only within the tenant's share, as an admission
                    $admittedRecord = $records->findFirstInState(self::STATE_FREE);
                    if ($admittedRecord === null || !$this->isAdmissibleCall($records, $callClass, $tenantId, $driveAdmissionTenantShares)) {
                        return false;
                    }
                }
            }
            $boundRecord = DriveAdmissionSlotRecord::create($declaredBodyLength > 0 ? self::STATE_READING_BODY : self::STATE_BOUND, $processId, time(), $admissionId, $tenantId);
            $boundRecord->processStartTime = $processStartTime;
            $boundRecord->callClass = $callClass;
            if ($declaredBodyLength > 0) {
                $boundRecord->declaredBodyLength = $declaredBodyLength;
                $boundRecord->progressCheckpointAt = time();
                $boundRecord->progressCheckpointBytes = $checkpointBytes;
            }
            $records->replace($admittedRecord->slotIndex, $boundRecord);
            return true;
        });
    }

    /** The child read its body whole: its record is BOUND (no progress rule any more) */
    public function markBodyRead(string $admissionId, int $processId): void
    {
        $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($admissionId, $processId): void {
            $record = $records->findByAdmissionId($admissionId);
            if ($record !== null && $record->state === self::STATE_READING_BODY && $record->processId === $processId) {
                $record->state = self::STATE_BOUND;
                $record->declaredBodyLength = 0;
                $record->progressCheckpointAt = 0;
                $record->progressCheckpointBytes = 0;
                $records->replace($record->slotIndex, $record);
            }
        });
    }

    /** Whether a main-pool child holds the record (READING_BODY or BOUND) */
    public static function isHeldByChild(DriveAdmissionSlotRecord $record): bool
    {
        return in_array($record->state, [self::STATE_READING_BODY, self::STATE_BOUND], true);
    }

    /** Frees the record of an admission held by `$processId` (the child's last shutdown function) */
    public function release(string $admissionId, int $processId): void
    {
        $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($admissionId, $processId): void {
            $record = $records->findByAdmissionId($admissionId);
            if ($record !== null && static::isHeldByChild($record) && $record->processId === $processId) {
                $records->replace($record->slotIndex, DriveAdmissionSlotRecord::free($record->slotIndex));
            }
        });
    }

    /**
     * The records as they are now (tests, the status of the gateway)
     *
     * @throws DriveAdmissionUnavailableException
     */
    public function readRecords(): DriveAdmissionSlotRecords
    {
        return $this->withLockedRecords(static fn (DriveAdmissionSlotRecords $records): DriveAdmissionSlotRecords => $records, false);
    }

    /**
     * Frees what no live request holds any more, in the deletion order of the design: spool files first, then records.
     */
    public function reconcile(DriveAdmissionSlotRecords $records): void
    {
        $now = time();
        $liveMainPoolProcessIds = $this->findMainPoolProcessIds();
        $killedProcessIds = [];
        foreach ($records->getElements() as $record) {
            if ($record->state !== self::STATE_READING_BODY || !$this->isHeldByLiveChild($record, $liveMainPoolProcessIds)) {
                continue;
            }
            $bodyProgressVerdict = $this->judgeBodyProgress($record, $now);
            if ($bodyProgressVerdict === self::BODY_PROGRESS_CHECKPOINT) {
                $records->replace($record->slotIndex, $record);
            } elseif ($bodyProgressVerdict === self::BODY_PROGRESS_TOO_SLOW && $this->killProcessOfRecord($record)) {
                $killedProcessIds[] = $record->processId;
            }
        }
        if ($killedProcessIds !== []) {
            $liveMainPoolProcessIds = $this->waitForProcessesToEnd($killedProcessIds);
        }
        $boundProcessIds = [];
        $recordsToFree = [];
        foreach ($records->getElements() as $record) {
            if ($record->state === self::STATE_ADMITTED && $record->since < $now - self::ADMISSION_TTL_SECONDS) {
                $recordsToFree[] = $record;
            } elseif (static::isHeldByChild($record) && $record->processId > 0) {
                if ($this->isHeldByLiveChild($record, $liveMainPoolProcessIds)) {
                    $boundProcessIds[$record->processId] = true;
                } else {
                    $recordsToFree[] = $record;
                }
            }
        }
        // a record that failed its checksum (now or earlier: kept as BOUND to pid 0) belongs to nobody known
        $unknownRecords = [];
        foreach ($records->getElements() as $record) {
            if ($record->state === self::STATE_UNKNOWN || ($record->state === self::STATE_BOUND && $record->processId === 0)) {
                $unknownRecords[] = $record;
            }
        }
        $unaccountedChildCount = max(0, count($liveMainPoolProcessIds) - count($boundProcessIds));
        $freeableUnknownCount = max(0, count($unknownRecords) - $unaccountedChildCount);
        foreach ($unknownRecords as $unknownRecord) {
            if ($freeableUnknownCount > 0 || $unknownRecord->since < $now - $this->staleSeconds) {
                $recordsToFree[] = $unknownRecord;
                $freeableUnknownCount--;
            }
        }
        $needsSpoolSweep = false;
        foreach ($recordsToFree as $record) {
            $needsSpoolSweep = $needsSpoolSweep || $record->state !== self::STATE_ADMITTED;
        }
        // a failed sweep frees no record of a child: its spool files may still be there (fail closed)
        $isSpoolClean = !$needsSpoolSweep || $this->sweepUnheldSpoolFiles();
        foreach ($recordsToFree as $record) {
            if ($isSpoolClean || $record->state === self::STATE_ADMITTED) {
                $records->replace($record->slotIndex, DriveAdmissionSlotRecord::free($record->slotIndex));
            }
        }
    }

    /**
     * The progress rule of a READING_BODY record (class docblock › Body progress): {@see BODY_PROGRESS_WAIT} within
     * the window; {@see BODY_PROGRESS_CHECKPOINT} when the child read enough (the record's checkpoint is moved to now,
     * or set when the bind could not read it); {@see BODY_PROGRESS_TOO_SLOW} when it did not or its progress cannot
     * be read.
     */
    public function judgeBodyProgress(DriveAdmissionSlotRecord $record, int $now): string
    {
        $elapsedSeconds = $now - $record->progressCheckpointAt;
        if ($elapsedSeconds < self::BODY_PROGRESS_WINDOW_SECONDS) {
            return self::BODY_PROGRESS_WAIT;
        }
        $readBytes = $this->readProcessReadBytes($record->processId);
        if ($readBytes === null) {
            return self::BODY_PROGRESS_TOO_SLOW;
        }
        $requiredBytes = min(self::MIN_BODY_BYTES_PER_SECOND * $elapsedSeconds, max(1, $record->declaredBodyLength));
        if ($record->progressCheckpointBytes > 0 && $readBytes - $record->progressCheckpointBytes < $requiredBytes) {
            return self::BODY_PROGRESS_TOO_SLOW;
        }
        $record->progressCheckpointAt = $now;
        $record->progressCheckpointBytes = $readBytes;
        return self::BODY_PROGRESS_CHECKPOINT;
    }

    /**
     * The bytes a process read so far (`rchar` of `/proc/<pid>/io`: its socket reads included); null when unreadable
     */
    public function readProcessReadBytes(int $processId): ?int
    {
        $ioStatistics = @file_get_contents($this->procRoot . '/' . $processId . '/io');
        if (!is_string($ioStatistics) || preg_match('/^rchar:\s*(\d+)$/m', $ioStatistics, $matches) !== 1) {
            return null;
        }
        return (int)$matches[1];
    }

    /**
     * Whether a record's child is alive: its pid is a live main-pool child **and** the same process (its start time is
     * the record's; a record without one counts by pid alone, never signalled). A reused pid holds no record.
     *
     * @param int[] $liveMainPoolProcessIds
     */
    public function isHeldByLiveChild(DriveAdmissionSlotRecord $record, array $liveMainPoolProcessIds): bool
    {
        if ($record->processId <= 0 || !in_array($record->processId, $liveMainPoolProcessIds, true)) {
            return false;
        }
        return $record->processStartTime === 0 || $this->readProcessStartTime($record->processId) === $record->processStartTime;
    }

    /**
     * The start time of a process (field 22 of `/proc/<pid>/stat`, clock ticks since boot); null when unreadable. The
     * fields are counted after the last `)`: the process name may hold spaces and parentheses.
     */
    public function readProcessStartTime(int $processId): ?int
    {
        $statistics = @file_get_contents($this->procRoot . '/' . $processId . '/stat');
        $nameEnd = is_string($statistics) ? strrpos($statistics, ')') : false;
        if ($nameEnd === false) {
            return null;
        }
        $fieldsAfterName = preg_split('/\s+/', trim(substr((string)$statistics, $nameEnd + 1)));
        // field 3 (state) is the first after the name, so field 22 is at index 19
        $startTime = $fieldsAfterName[19] ?? null;
        return is_string($startTime) && ctype_digit($startTime) ? (int)$startTime : null;
    }

    /**
     * Ends the child of a record (SIGKILL) only when it is still the same process: its start time is read again right
     * before the signal (PHP has no `pidfd`); a record without a start time is never signalled.
     */
    protected function killProcessOfRecord(DriveAdmissionSlotRecord $record): bool
    {
        if ($record->processStartTime === 0 || $this->readProcessStartTime($record->processId) !== $record->processStartTime) {
            return false;
        }
        return $this->killProcess($record->processId);
    }

    /** Sends SIGKILL to a pid; false when the signal could not be sent */
    protected function killProcess(int $processId): bool
    {
        return function_exists('posix_kill') && posix_kill($processId, 9);
    }

    /**
     * Waits briefly (at most 1 s) for killed children to be gone (their master reaps them).
     *
     * @param int[] $processIds
     * @return int[] the live main-pool children afterwards
     */
    protected function waitForProcessesToEnd(array $processIds): array
    {
        $waitUntil = microtime(true) + 1.0;
        do {
            $liveMainPoolProcessIds = $this->findMainPoolProcessIds();
            if (array_intersect($processIds, $liveMainPoolProcessIds) === []) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $waitUntil);
        return $liveMainPoolProcessIds;
    }

    /**
     * Deletes every file of the spool directory (PHP's `php://input` spool, `upload_tmp_dir`) that no live process
     * holds open: what a killed child left behind.
     *
     * @return bool true when no unheld file is left; false when the directory could not be read or a file not deleted
     */
    public function sweepUnheldSpoolFiles(): bool
    {
        if ($this->spoolDirectory === null || !is_dir($this->spoolDirectory)) {
            return true;
        }
        $spoolDirectory = (string)realpath($this->spoolDirectory);
        $heldPaths = [];
        foreach (glob($this->procRoot . '/[0-9]*/fd/*', GLOB_NOSORT) ?: [] as $descriptorLink) {
            $target = @readlink($descriptorLink);
            if (is_string($target) && str_starts_with($target, $spoolDirectory . '/')) {
                $heldPaths[$target] = true;
            }
        }
        $entryNames = @scandir($spoolDirectory);
        if ($entryNames === false) {
            return false;
        }
        $isClean = true;
        foreach ($entryNames as $entryName) {
            $entryPath = $spoolDirectory . '/' . $entryName;
            if ($entryName === '.' || $entryName === '..' || isset($heldPaths[$entryPath]) || !is_file($entryPath) || is_link($entryPath)) {
                continue;
            }
            if (!@unlink($entryPath) && file_exists($entryPath)) {
                $isClean = false;
            }
        }
        return $isClean;
    }

    /** @return int[] the pids of this pod's FPM children of the pool this slot file counts ({@see getPoolProcessName()}) */
    public function findMainPoolProcessIds(): array
    {
        $processIds = [];
        foreach (glob($this->procRoot . '/[0-9]*/cmdline', GLOB_NOSORT) ?: [] as $commandLinePath) {
            $commandLine = @file_get_contents($commandLinePath);
            if (is_string($commandLine) && str_starts_with(rtrim($commandLine, "\0 "), $this->getPoolProcessName())) {
                $processIds[] = (int)basename(dirname($commandLinePath));
            }
        }
        return $processIds;
    }

    public static function packRecord(DriveAdmissionSlotRecord $record): string
    {
        $body = pack(self::RECORD_FORMAT, $record->state, $record->processId, pack('J', $record->since), $record->admissionId, $record->tenantId, pack('J', $record->declaredBodyLength), pack('J', $record->progressCheckpointAt), pack('J', $record->progressCheckpointBytes), pack('J', $record->processStartTime), match ($record->callClass) { self::CALL_CLASS_BACKGROUND => 'B', self::CALL_CLASS_PREVIEW => 'P', default => 'I' });
        return $body . pack('N', crc32($body));
    }

    /** A record of the file; UNKNOWN when its checksum or state is broken */
    public static function unpackRecord(string $bytes, int $slotIndex, int $readAt): DriveAdmissionSlotRecord
    {
        if (strlen($bytes) !== self::RECORD_BYTES) {
            return DriveAdmissionSlotRecord::unknown($slotIndex, $readAt);
        }
        $body = substr($bytes, 0, self::RECORD_BYTES - 4);
        $checksum = unpack('N', substr($bytes, -4))[1];
        $fields = unpack('a1state/NprocessId/a8since/a32admissionId/a40tenantId/a8declaredBodyLength/a8progressCheckpointAt/a8progressCheckpointBytes/a8processStartTime/a1callClass', $body);
        if ($checksum !== crc32($body) || !is_array($fields) || !in_array($fields['state'], [self::STATE_FREE, self::STATE_ADMITTED, self::STATE_READING_BODY, self::STATE_BOUND], true)) {
            return DriveAdmissionSlotRecord::unknown($slotIndex, $readAt);
        }
        $since = unpack('J', str_pad($fields['since'], 8, "\0"))[1];
        $record = DriveAdmissionSlotRecord::create($fields['state'], (int)$fields['processId'], (int)$since, rtrim($fields['admissionId'], "\0"), rtrim($fields['tenantId'], "\0"));
        $record->slotIndex = $slotIndex;
        $record->declaredBodyLength = (int)unpack('J', str_pad($fields['declaredBodyLength'], 8, "\0"))[1];
        $record->progressCheckpointAt = (int)unpack('J', str_pad($fields['progressCheckpointAt'], 8, "\0"))[1];
        $record->progressCheckpointBytes = (int)unpack('J', str_pad($fields['progressCheckpointBytes'], 8, "\0"))[1];
        $record->processStartTime = (int)unpack('J', str_pad($fields['processStartTime'], 8, "\0"))[1];
        $record->callClass = match ($fields['callClass']) { 'B' => self::CALL_CLASS_BACKGROUND, 'P' => self::CALL_CLASS_PREVIEW, default => self::CALL_CLASS_INTERACTIVE };
        return $record;
    }

    /**
     * Runs `$work` on the records under an exclusive lock and writes them back (when `$isWriting`). A missing or short
     * file reads as UNKNOWN records (occupied); a corrupt record keeps the time it was first seen (written back as
     * UNKNOWN-since, so the stale rule can free it).
     *
     * @template T
     * @param callable(DriveAdmissionSlotRecords): T $work
     * @return T
     * @throws DriveAdmissionUnavailableException
     */
    protected function withLockedRecords(callable $work, bool $isWriting = true): mixed
    {
        $fileHandle = @fopen($this->path, 'c+');
        if ($fileHandle === false) {
            throw new DriveAdmissionUnavailableException('The admission slot file cannot be opened.');
        }
        try {
            if (!flock($fileHandle, LOCK_EX)) {
                throw new DriveAdmissionUnavailableException('The admission slot file cannot be locked.');
            }
            $contents = stream_get_contents($fileHandle) ?: '';
            $records = new DriveAdmissionSlotRecords();
            $readAt = time();
            for ($slotIndex = 0; $slotIndex < $this->slotCount; $slotIndex++) {
                $record = static::unpackRecord(substr($contents, $slotIndex * self::RECORD_BYTES, self::RECORD_BYTES), $slotIndex, $readAt);
                $records->add($record);
            }
            $result = $work($records);
            if ($isWriting) {
                $packedRecords = '';
                foreach ($records->getElements() as $record) {
                    // an UNKNOWN record is written as BOUND to pid 0 since its first sight: still occupied, and the
                    // stale rule can count its age
                    $packedRecords .= static::packRecord($record->state === self::STATE_UNKNOWN
                        ? DriveAdmissionSlotRecord::create(self::STATE_BOUND, 0, $record->since, 'unknown-' . $record->slotIndex, self::DEFAULT_TENANT_ID)
                        : $record);
                }
                // overwritten in place, never truncated first: a child killed mid-write leaves records that fail
                // their checksum one by one, not an empty file (every slot UNKNOWN: the pod refusing for staleSeconds)
                $this->writeRecordsInPlace($fileHandle, $packedRecords);
            }
            return $result;
        } finally {
            flock($fileHandle, LOCK_UN);
            fclose($fileHandle);
        }
    }

    /**
     * Writes the packed records over the file from its start, every byte of them (a short write is continued, a write
     * that makes no progress fails), flushes them and cuts the file to their length. Any step that fails throws: an
     * admission, bind or release whose record did not reach the file is never answered as done (the caller answers 503
     * or keeps the slot held). What a failed write left behind is either the old record or one that fails its checksum
     * (UNKNOWN: occupied), never a free slot that was given out.
     *
     * @param resource $fileHandle
     * @throws DriveAdmissionUnavailableException
     */
    protected function writeRecordsInPlace(mixed $fileHandle, string $packedRecords): void
    {
        if (!rewind($fileHandle)) {
            throw new DriveAdmissionUnavailableException('The admission slot file cannot be rewound.');
        }
        $totalBytes = strlen($packedRecords);
        $writtenBytes = 0;
        while ($writtenBytes < $totalBytes) {
            $chunkBytes = $this->writeBytes($fileHandle, substr($packedRecords, $writtenBytes));
            if ($chunkBytes === false || $chunkBytes <= 0) {
                throw new DriveAdmissionUnavailableException(sprintf('The admission slot file cannot be written (%d of %d bytes).', $writtenBytes, $totalBytes));
            }
            $writtenBytes += $chunkBytes;
        }
        if (!$this->flushBytes($fileHandle)) {
            throw new DriveAdmissionUnavailableException('The admission slot file cannot be flushed.');
        }
        if (!$this->truncateFile($fileHandle, $totalBytes)) {
            throw new DriveAdmissionUnavailableException('The admission slot file cannot be cut to its records.');
        }
    }

    /**
     * One `fwrite` of the records (a test subclass simulates a failing or short write)
     *
     * @param resource $fileHandle
     */
    protected function writeBytes(mixed $fileHandle, string $bytes): int|false
    {
        return @fwrite($fileHandle, $bytes);
    }

    /** @param resource $fileHandle */
    protected function flushBytes(mixed $fileHandle): bool
    {
        return @fflush($fileHandle);
    }

    /** @param resource $fileHandle */
    protected function truncateFile(mixed $fileHandle, int $length): bool
    {
        return @ftruncate($fileHandle, $length);
    }
}

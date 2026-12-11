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
 *   `READING_BODY` (a main-pool child reads the body; it must be whole by the record's `bodyDeadline`), `BOUND` (a
 *   main-pool child holds it until its last shutdown function ran) and `UNKNOWN` (a record that failed its checksum,
 *   or a missing or short file: occupied).
 * - **Body deadline.** A child still reading its body after `bodyDeadline` (a trickle that keeps nginx's read timeout
 *   alive while PHP's read blocks, so the child's own rate check never runs) is ended with SIGKILL by the next
 *   reconcile; its record is freed once the child is gone, after the spool sweep.
 * - **Reconcile** (before every admission): an `ADMITTED` record past its time is freed; a `BOUND` record whose pid is
 *   no FPM child of this pod any more is freed **after** every spool file no live process holds is deleted; an
 *   `UNKNOWN` record is freed when no live main-pool child is unaccounted for, or after {@see $staleSeconds}
 *   (`request_terminate_timeout`), again after the spool sweep. A sweep that fails (the spool directory unreadable, a
 *   file that cannot be deleted) frees no record of a child: the capacity stays held until the spool is clean.
 * - **Size.** `slotCount` records = `pm.max_children` − 2 of the main pool: two children always stay for the probes.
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

    /** state (1), pid (4), since (8), admission id (32), tenant (32), body deadline (8), crc32 (4) */
    public const int RECORD_BYTES = 89;

    public const string RECORD_FORMAT = 'a1Na8a32a32a8';

    public const string DEFAULT_TENANT_ID = 'default';

    /** The process name of a main-pool child (`php-fpm: pool www`) */
    public const string MAIN_POOL_PROCESS_NAME = 'php-fpm: pool www';

    public function __construct(
        public readonly string $path,
        public readonly int $slotCount,
        public readonly ?string $spoolDirectory = null,
        public readonly int $staleSeconds = 900,
        public readonly string $procRoot = '/proc'
    ) {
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
        return new static(
            (string)($serverParameters[self::SLOT_FILE_PARAMETER] ?? '') !== '' ? (string)$serverParameters[self::SLOT_FILE_PARAMETER] : self::DEFAULT_PATH,
            $slotCount > 0 && $slotCount <= 1024 ? $slotCount : self::DEFAULT_SLOT_COUNT,
            $spoolDirectory !== '' ? $spoolDirectory : null,
            $staleSeconds > 0 ? $staleSeconds : 900
        );
    }

    /**
     * A fresh file of free records (the entrypoint, before FPM starts)
     *
     * @throws DriveAdmissionUnavailableException the file cannot be written (the entrypoint stops)
     */
    public function initialize(): void
    {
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
     * Reserves a slot for an answered credential; null when none is free (the admit pool answers 429) or the file
     * cannot be opened (503).
     *
     * @throws DriveAdmissionUnavailableException the slot file cannot be opened or locked
     */
    public function admit(string $tenantId = self::DEFAULT_TENANT_ID): ?string
    {
        return $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($tenantId): ?string {
            $this->reconcile($records);
            $freeRecord = $records->findFirstInState(self::STATE_FREE);
            if ($freeRecord === null) {
                return null;
            }
            $admissionId = bin2hex(random_bytes(16));
            $records->replace($freeRecord->slotIndex, DriveAdmissionSlotRecord::create(self::STATE_ADMITTED, 0, time(), $admissionId, $tenantId));
            return $admissionId;
        });
    }

    /**
     * Binds an admission to the calling child's pid. An admission that expired (or was freed) is taken again when a
     * slot is free; false = none (the child answers 429 at once). A record the same pid still holds (its shutdown did
     * not run) is released first. With a `$bodyDeadline` (Unix seconds) the record is READING_BODY until
     * {@see markBodyRead()}; past the deadline the reconcile ends the child.
     *
     * @throws DriveAdmissionUnavailableException
     */
    public function bind(string $admissionId, int $processId, string $tenantId = self::DEFAULT_TENANT_ID, int $bodyDeadline = 0): bool
    {
        return $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($admissionId, $processId, $tenantId, $bodyDeadline): bool {
            foreach ($records->getElements() as $record) {
                if (static::isHeldByChild($record) && $record->processId === $processId && $record->admissionId !== $admissionId) {
                    $records->replace($record->slotIndex, DriveAdmissionSlotRecord::free($record->slotIndex));
                }
            }
            $admittedRecord = $records->findByAdmissionId($admissionId);
            if ($admittedRecord === null || ($admittedRecord->state === self::STATE_ADMITTED && $admittedRecord->since < time() - self::ADMISSION_TTL_SECONDS)) {
                $this->reconcile($records);
                $admittedRecord = $records->findByAdmissionId($admissionId) ?? $records->findFirstInState(self::STATE_FREE);
                if ($admittedRecord === null) {
                    return false;
                }
            }
            $boundRecord = DriveAdmissionSlotRecord::create($bodyDeadline > 0 ? self::STATE_READING_BODY : self::STATE_BOUND, $processId, time(), $admissionId, $tenantId);
            $boundRecord->bodyDeadline = max(0, $bodyDeadline);
            $records->replace($admittedRecord->slotIndex, $boundRecord);
            return true;
        });
    }

    /** The child read its body whole: its record is BOUND (no body deadline any more) */
    public function markBodyRead(string $admissionId, int $processId): void
    {
        $this->withLockedRecords(function (DriveAdmissionSlotRecords $records) use ($admissionId, $processId): void {
            $record = $records->findByAdmissionId($admissionId);
            if ($record !== null && $record->state === self::STATE_READING_BODY && $record->processId === $processId) {
                $record->state = self::STATE_BOUND;
                $record->bodyDeadline = 0;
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
            if ($record->state === self::STATE_READING_BODY && $record->bodyDeadline > 0 && $record->bodyDeadline < $now
                && $record->processId > 0 && in_array($record->processId, $liveMainPoolProcessIds, true) && $this->killProcess($record->processId)) {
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
                if (in_array($record->processId, $liveMainPoolProcessIds, true)) {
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

    /** Ends a main-pool child past its body deadline (SIGKILL); false when the signal could not be sent */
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

    /** @return int[] the pids of this pod's main-pool FPM children */
    public function findMainPoolProcessIds(): array
    {
        $processIds = [];
        foreach (glob($this->procRoot . '/[0-9]*/cmdline', GLOB_NOSORT) ?: [] as $commandLinePath) {
            $commandLine = @file_get_contents($commandLinePath);
            if (is_string($commandLine) && str_starts_with(rtrim($commandLine, "\0 "), self::MAIN_POOL_PROCESS_NAME)) {
                $processIds[] = (int)basename(dirname($commandLinePath));
            }
        }
        return $processIds;
    }

    public static function packRecord(DriveAdmissionSlotRecord $record): string
    {
        $body = pack(self::RECORD_FORMAT, $record->state, $record->processId, pack('J', $record->since), $record->admissionId, $record->tenantId, pack('J', $record->bodyDeadline));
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
        $fields = unpack('a1state/NprocessId/a8since/a32admissionId/a32tenantId/a8bodyDeadline', $body);
        if ($checksum !== crc32($body) || !is_array($fields) || !in_array($fields['state'], [self::STATE_FREE, self::STATE_ADMITTED, self::STATE_READING_BODY, self::STATE_BOUND], true)) {
            return DriveAdmissionSlotRecord::unknown($slotIndex, $readAt);
        }
        $since = unpack('J', str_pad($fields['since'], 8, "\0"))[1];
        $record = DriveAdmissionSlotRecord::create($fields['state'], (int)$fields['processId'], (int)$since, rtrim($fields['admissionId'], "\0"), rtrim($fields['tenantId'], "\0"));
        $record->slotIndex = $slotIndex;
        $record->bodyDeadline = (int)unpack('J', str_pad($fields['bodyDeadline'], 8, "\0"))[1];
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
                rewind($fileHandle);
                fwrite($fileHandle, $packedRecords);
                fflush($fileHandle);
                ftruncate($fileHandle, strlen($packedRecords));
            }
            return $result;
        } finally {
            flock($fileHandle, LOCK_UN);
            fclose($fileHandle);
        }
    }
}

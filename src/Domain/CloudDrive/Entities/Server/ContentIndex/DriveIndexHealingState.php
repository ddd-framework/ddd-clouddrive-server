<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What the maintenance's self-healing of the content index keeps between its runs
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService}): where the slow sweep over the files stands,
 * when it last ran and when it last went through every file, what it found in the current pass, and the points
 * without a meaning vector it last counted. Stored as JSON in the tenant's store
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::STATE_STORAGE_KEY}); read by
 * `app:drive:index:status` and `/metrics`. Nothing stored yet: every value empty, the sweep starts at the first file.
 */
class DriveIndexHealingState extends ValueObject
{
    /** @var int The sweep continues after this node id (0: from the first file) */
    public int $sweepAfterNodeId = 0;

    /** @var int|null When the sweep last ran (Unix seconds) */
    public ?int $lastSweepAt = null;

    /** @var int|null When the sweep last finished a pass over every file (Unix seconds) */
    public ?int $lastSweepPassCompletedAt = null;

    /** @var int Files the current pass looked at */
    public int $passCheckedFileCount = 0;

    /** @var int Files of the current pass without any index point, queued at backfill priority */
    public int $passQueuedFileCount = 0;

    /** @var int Text derivations the current pass requested (no stored text, or a FAILED one retried) */
    public int $passRequestedTextCount = 0;

    /** @var int Files of the current pass whose text extraction failed for good (`heal.maxRetries` used up) */
    public int $passFinalTextCount = 0;

    /** @var int|null The tenant's points without a meaning vector when the maintenance last counted (null: not counted) */
    public ?int $pointsWithoutVector = null;

    /** @var int|null When they were counted (Unix seconds) */
    public ?int $pointsWithoutVectorCountedAt = null;

    /**
     * @var string|null Why the last run stopped before its work ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE});
     *     null when the last run did its work
     */
    public ?string $lastStoppedReason = null;

    /** @var int|null When a run last stopped (Unix seconds) */
    public ?int $lastStoppedAt = null;

    /** @var int The runs in a row that stopped (0 after a run that did its work) */
    public int $stoppedRunCount = 0;

    /** Notes a run that stopped before its work for `$reason` */
    public function noteStoppedRun(string $reason, int $now): void
    {
        $this->lastStoppedReason = $reason;
        $this->lastStoppedAt = $now;
        $this->stoppedRunCount++;
    }

    /** Notes a run that did its work: the stop is over (its time stays) */
    public function noteCompletedRun(): void
    {
        $this->lastStoppedReason = null;
        $this->stoppedRunCount = 0;
    }

    /** Starts the next pass over the files */
    public function startNextPass(int $now): void
    {
        $this->sweepAfterNodeId = 0;
        $this->lastSweepPassCompletedAt = $now;
        $this->passCheckedFileCount = 0;
        $this->passQueuedFileCount = 0;
        $this->passRequestedTextCount = 0;
        $this->passFinalTextCount = 0;
    }

    public function toStoredJson(): string
    {
        return (string)json_encode([
            'sweepAfterNodeId' => $this->sweepAfterNodeId,
            'lastSweepAt' => $this->lastSweepAt,
            'lastSweepPassCompletedAt' => $this->lastSweepPassCompletedAt,
            'passCheckedFileCount' => $this->passCheckedFileCount,
            'passQueuedFileCount' => $this->passQueuedFileCount,
            'passRequestedTextCount' => $this->passRequestedTextCount,
            'passFinalTextCount' => $this->passFinalTextCount,
            'pointsWithoutVector' => $this->pointsWithoutVector,
            'pointsWithoutVectorCountedAt' => $this->pointsWithoutVectorCountedAt,
            'lastStoppedReason' => $this->lastStoppedReason,
            'lastStoppedAt' => $this->lastStoppedAt,
            'stoppedRunCount' => $this->stoppedRunCount,
        ]);
    }

    /** The stored state; an empty one for nothing stored or what cannot be read */
    public static function fromStoredJson(?string $json): static
    {
        $driveIndexHealingState = new static();
        $decoded = $json !== null ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return $driveIndexHealingState;
        }
        $driveIndexHealingState->sweepAfterNodeId = max(0, (int)($decoded['sweepAfterNodeId'] ?? 0));
        $driveIndexHealingState->lastSweepAt = static::readOptionalInteger($decoded['lastSweepAt'] ?? null);
        $driveIndexHealingState->lastSweepPassCompletedAt = static::readOptionalInteger($decoded['lastSweepPassCompletedAt'] ?? null);
        $driveIndexHealingState->passCheckedFileCount = max(0, (int)($decoded['passCheckedFileCount'] ?? 0));
        $driveIndexHealingState->passQueuedFileCount = max(0, (int)($decoded['passQueuedFileCount'] ?? 0));
        $driveIndexHealingState->passRequestedTextCount = max(0, (int)($decoded['passRequestedTextCount'] ?? 0));
        $driveIndexHealingState->passFinalTextCount = max(0, (int)($decoded['passFinalTextCount'] ?? 0));
        $driveIndexHealingState->pointsWithoutVector = static::readOptionalInteger($decoded['pointsWithoutVector'] ?? null);
        $driveIndexHealingState->pointsWithoutVectorCountedAt = static::readOptionalInteger($decoded['pointsWithoutVectorCountedAt'] ?? null);
        $driveIndexHealingState->lastStoppedReason = is_string($decoded['lastStoppedReason'] ?? null) ? $decoded['lastStoppedReason'] : null;
        $driveIndexHealingState->lastStoppedAt = static::readOptionalInteger($decoded['lastStoppedAt'] ?? null);
        $driveIndexHealingState->stoppedRunCount = max(0, (int)($decoded['stoppedRunCount'] ?? 0));
        return $driveIndexHealingState;
    }

    protected static function readOptionalInteger(mixed $value): ?int
    {
        return is_numeric($value) ? (int)$value : null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('driveIndexHealingState');
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What one run of the content index's self-healing did ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::runHealing()}):
 * FAILED tasks of a cause outside the file retried or made final, files whose points lack a meaning vector queued, and
 * the slow sweep's files without any point queued and texts requested. On a dry run the counts are what a real run
 * would do.
 */
class DriveIndexHealing extends ValueObject
{
    public bool $isDryRun = false;

    /** @var string|null Why nothing ran (the index off, no task table, no write allowed, the search service down) */
    public ?string $skippedReason = null;

    /**
     * @var string|null What the run did about a missing collection: {@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::COLLECTION_PROVISIONED},
     *     `COLLECTION_PROVISION_DUE` (dry run) or `COLLECTION_PROVISION_FAILED`; null when the collection existed or the engine did not answer
     */
    public ?string $collectionProvisioning = null;

    /** @var int Files the run queued after it provisioned the missing collection (as `app:drive:index:reconcile`) */
    public int $collectionProvisionQueuedFileCount = 0;

    /** @var string|null Why the missing collection could not be provisioned (the engine's answer) */
    public ?string $collectionProvisionProblem = null;

    /** @var string|null An existing collection whose dense vectors have another size than the settings (never recreated by the maintenance) */
    public ?string $collectionDimensionsProblem = null;

    public ?DriveIndexFailedTaskRetries $failedTaskRetries = null;

    /** @var string|null Why the points without a meaning vector were not looked at (no document embedder, rate 0) */
    public ?string $vectorsSkippedReason = null;

    /** @var int|null The tenant's points without a meaning vector (passages left without one on purpose not counted) */
    public ?int $pointsWithoutVector = null;

    /** @var int Files whose points lack a meaning vector queued at backfill priority */
    public int $vectorQueuedFileCount = 0;

    /** @var string|null Why the sweep did not run (rate 0, an engine without point reads) */
    public ?string $sweepSkippedReason = null;

    /** @var int Files the sweep looked at in this run */
    public int $sweepCheckedFileCount = 0;

    /** @var int Files without any index point queued at backfill priority */
    public int $sweepQueuedFileCount = 0;

    /** @var int Text derivations requested for files without a stored text */
    public int $sweepRequestedTextCount = 0;

    /** @var int Text derivations requested again for a FAILED extraction (`heal.retryPauseHours` passed) */
    public int $sweepRetriedTextCount = 0;

    /** @var int Files whose FAILED extraction is final (`heal.maxRetries` used up): its reason stays */
    public int $sweepFinalTextCount = 0;

    /** @var bool Whether the sweep finished its pass over every file in this run (the next starts at the first) */
    public bool $isSweepPassCompleted = false;

    /** @var int The node id the sweep of this run started after (0: the first file) */
    public int $sweepFromNodeId = 0;

    /** @var int The node id the sweep of this run handled last (its cursor for the next run unless the pass completed) */
    public int $sweepToNodeId = 0;

    /**
     * @var string|null Why the sweep of this run ended before its batch was through
     *     ({@see \DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService::SWEEP_STOP_TEXT_BUDGET}); null when it was
     */
    public ?string $sweepStopReason = null;

    /** @var int Files the sweep left for a later pass because the run may request no text derivation (`heal.textRequestsPerRun` 0) */
    public int $sweepOwedTextCount = 0;

    /**
     * @var string|null Why the state of this run is not where the next run reads it: the store refused the write, or
     *     reads an older object back (the next run would start at the old cursor); null when it reads back as written
     */
    public ?string $stateStoreProblem = null;

    public function getFailedTaskRetries(): DriveIndexFailedTaskRetries
    {
        return $this->failedTaskRetries ?? new DriveIndexFailedTaskRetries();
    }

    public function hasWork(): bool
    {
        return $this->getFailedTaskRetries()->hasWork() || $this->vectorQueuedFileCount + $this->sweepQueuedFileCount
            + $this->sweepRequestedTextCount + $this->sweepRetriedTextCount + $this->sweepFinalTextCount > 0;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

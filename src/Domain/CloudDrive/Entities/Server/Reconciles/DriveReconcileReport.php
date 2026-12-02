<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Reconciles;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveObjectImportReport;

/**
 * The counters of `app:drive:reconcile` (`DriveReconcileService::reconcileBlobObjects()`): blobs checked against the
 * store, findings so far, bytes read with `--verifyContent`. Builds the progress line printed during the run and the
 * summary line at its end. Lines name counts, never content.
 */
class DriveReconcileReport extends ValueObject
{
    /** Blobs of this run (states with an object, capped by maxBlobs), counted at the start; the progress lines relate to it */
    public int $totalBlobs = 0;

    /** Blobs looked at */
    public int $checkedBlobs = 0;

    /** Blobs whose object is missing in the store */
    public int $missingBlobs = 0;

    /** Blobs whose object has another size or sha256 (only with `--verifyContent`) */
    public int $mismatchedBlobs = 0;

    /** Bytes read to compare the content (only with `--verifyContent`) */
    public int $verifiedBytes = 0;

    public bool $isContentVerified = false;

    public bool $isApplied = false;

    /** @var string[] one line per blob found wrong, then the summary line */
    public array $lines = [];

    /** `progress: 1200 of 3900 blobs checked, 2 without their object, 1 with other content, 1.20 GB read, 9.8 MB/s, 125 s` */
    public function buildProgressLine(float $elapsedSeconds): string
    {
        return sprintf(
            'progress: %d of %d blobs checked, %d without their object%s, %d s',
            $this->checkedBlobs,
            $this->totalBlobs,
            $this->missingBlobs,
            $this->isContentVerified
                ? sprintf(
                    ', %d with other content, %s read, %s/s',
                    $this->mismatchedBlobs,
                    DriveObjectImportReport::formatBytes($this->verifiedBytes),
                    DriveObjectImportReport::formatBytes((int)($elapsedSeconds > 0 ? $this->verifiedBytes / $elapsedSeconds : 0))
                )
                : '',
            (int)$elapsedSeconds
        );
    }

    public function buildSummaryLine(): string
    {
        return sprintf(
            'reconcile: %d blobs checked, %d without their object%s%s',
            $this->checkedBlobs,
            $this->missingBlobs,
            $this->isContentVerified ? sprintf(', %d with other content (size, sha256 compared)', $this->mismatchedBlobs) : '',
            $this->isApplied ? ' (marked FAILED)' : ' (report only; --apply marks them)'
        );
    }

    public function hasFindings(): bool
    {
        return $this->missingBlobs > 0 || $this->mismatchedBlobs > 0;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}

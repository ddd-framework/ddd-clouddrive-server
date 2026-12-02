<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The result of `app:drive:import-objects`: the objects of the drive's blobs copied from another store into the
 * drive's store, each checked against the blob's size and sha256 before it is written. Lines name blob ids and
 * storage keys, never content.
 */
class DriveObjectImportReport extends ValueObject
{
    /** Blobs looked at */
    public int $checkedBlobs = 0;

    /** Objects written (blobs and their derived objects); in a dry run: would be written */
    public int $copiedObjects = 0;

    /** Blob objects already in the drive's store with the expected size (and sha256 with --verifyExisting) */
    public int $presentObjects = 0;

    /** Blobs that have no object to copy by their state (UPLOADING, PURGING) */
    public int $skippedBlobs = 0;

    /** Blobs whose state says they have an object, but the source store has none */
    public int $missingObjects = 0;

    /** Source or target objects whose size or sha256 differ from the blob: never written */
    public int $mismatchedObjects = 0;

    /** Store errors */
    public int $failedObjects = 0;

    public bool $isDryRun = false;

    /** Bytes read from the source and written (a dry run: the sizes the source answers for the objects to copy) */
    public int $transferredBytes = 0;

    /** Blobs of this run (of its shard), counted at the start; the progress lines relate to it */
    public int $totalBlobs = 0;

    /** @var string[] */
    public array $lines = [];

    public function hasProblems(): bool
    {
        return $this->missingObjects > 0 || $this->mismatchedObjects > 0 || $this->failedObjects > 0;
    }

    public function buildSummaryLine(): string
    {
        return sprintf(
            'import-objects%s: %d blobs checked, %d objects %s, %d already present, %d skipped by state, %d missing in the source, %d mismatched, %d failed, %s',
            $this->isDryRun ? ' (dry run: existence and size by HEAD, sha256 at the real run)' : '',
            $this->checkedBlobs,
            $this->copiedObjects,
            $this->isDryRun ? 'to copy' : 'copied',
            $this->presentObjects,
            $this->skippedBlobs,
            $this->missingObjects,
            $this->mismatchedObjects,
            $this->failedObjects,
            static::formatBytes($this->transferredBytes) . ($this->isDryRun ? ' to copy' : ' copied')
        );
    }

    /** `progress: 1200 of 3900 blobs, 1.2 GB copied, 9.8 MB/s, 125 s` */
    public function buildProgressLine(float $elapsedSeconds): string
    {
        return sprintf(
            'progress: %d of %d blobs, %s %s, %s/s, %d s',
            $this->checkedBlobs,
            $this->totalBlobs,
            static::formatBytes($this->transferredBytes),
            $this->isDryRun ? 'to copy' : 'copied',
            static::formatBytes((int)($elapsedSeconds > 0 ? $this->transferredBytes / $elapsedSeconds : 0)),
            (int)$elapsedSeconds
        );
    }

    public static function formatBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1073741824 => sprintf('%.2f GB', $bytes / 1073741824),
            $bytes >= 1048576 => sprintf('%.1f MB', $bytes / 1048576),
            $bytes >= 1024 => sprintf('%.1f KB', $bytes / 1024),
            default => $bytes . ' B',
        };
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}

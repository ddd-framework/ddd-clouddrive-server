<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a backfill of document texts requested, or would request on a dry run
 * (`app:drive:index:text-backfill --reason=NO_TEXT_LAYER`): released PDFs whose stored text has no text layer and was
 * never read by OCR (or OCR was off or unavailable then).
 */
class DriveDocumentTextBackfill extends ValueObject
{
    /** @var int The most blob ids {@see $driveBlobIds} lists */
    public const int MAX_LISTED_BLOB_IDS = 200;

    /** @var bool Nothing was sent: the count is what a real run would request */
    public bool $isDryRun = false;

    /** @var int Released PDFs whose stored text was looked at */
    public int $examinedBlobCount = 0;

    /** @var int Blobs whose text derivation was requested (or would be on a dry run) */
    public int $requestedBlobCount = 0;

    /** @var int[] The first {@see MAX_LISTED_BLOB_IDS} requested blob ids */
    public array $driveBlobIds = [];

    /** @var string|null Why nothing was requested (content index or OCR off, no write allowed); null when the run looked */
    public ?string $skippedReason = null;

    public function addRequestedBlob(int $driveBlobId): void
    {
        $this->requestedBlobCount++;
        if (count($this->driveBlobIds) < self::MAX_LISTED_BLOB_IDS) {
            $this->driveBlobIds[] = $driveBlobId;
        }
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

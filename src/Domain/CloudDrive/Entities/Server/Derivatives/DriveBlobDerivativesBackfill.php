<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Derivatives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;

/**
 * What a backfill of derivatives requested, or would request on a dry run: released blobs without their derivatives
 * by source family ({@see DriveBlobDerivativesService::backfillDerivatives()}, `app:drive:derivatives:backfill`, the
 * maintenance's backfill)
 */
class DriveBlobDerivativesBackfill extends ValueObject
{
    /** @var bool Nothing was written: the counts are what a real run would request */
    public bool $isDryRun = false;

    /** @var int Pictures (JPEG, PNG, GIF, WebP, HEIC, SVG) */
    public int $pictureBlobs = 0;

    /** @var int PDFs within `derivatives.maxPdfSourceBytes` */
    public int $pdfBlobs = 0;

    /** @var int Office documents within `officeRenditions.maxSourceBytes` (where Office previews are on) */
    public int $officeBlobs = 0;

    /** @var int Text, code, CSV and Markdown files (their excerpt) */
    public int $textBlobs = 0;

    /** @var string|null Why Office documents were left out (Office previews off here); null when they were taken */
    public ?string $officeSkippedReason = null;

    /** @var int[] The first {@see MAX_LISTED_BLOB_IDS} blob ids requested (or found on a dry run) */
    public array $driveBlobIds = [];

    /** @var int The most blob ids {@see $driveBlobIds} lists */
    public const int MAX_LISTED_BLOB_IDS = 200;

    /** Counts blobs of a source family ({@see DriveBlobDerivativesService::SOURCE_FAMILIES}) and lists their ids */
    public function addBlobsOfSourceFamily(string $sourceFamily, array $driveBlobIds): void
    {
        $blobCount = count($driveBlobIds);
        match ($sourceFamily) {
            DriveBlobDerivativesService::SOURCE_FAMILY_PICTURE => $this->pictureBlobs += $blobCount,
            DriveBlobDerivativesService::SOURCE_FAMILY_PDF => $this->pdfBlobs += $blobCount,
            DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE => $this->officeBlobs += $blobCount,
            DriveBlobDerivativesService::SOURCE_FAMILY_TEXT => $this->textBlobs += $blobCount,
            default => null,
        };
        foreach ($driveBlobIds as $driveBlobId) {
            if (count($this->driveBlobIds) >= self::MAX_LISTED_BLOB_IDS) {
                break;
            }
            $this->driveBlobIds[] = (int)$driveBlobId;
        }
    }

    /** The blobs of one source family */
    public function countBlobsOfSourceFamily(string $sourceFamily): int
    {
        return match ($sourceFamily) {
            DriveBlobDerivativesService::SOURCE_FAMILY_PICTURE => $this->pictureBlobs,
            DriveBlobDerivativesService::SOURCE_FAMILY_PDF => $this->pdfBlobs,
            DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE => $this->officeBlobs,
            DriveBlobDerivativesService::SOURCE_FAMILY_TEXT => $this->textBlobs,
            default => 0,
        };
    }

    public function countBlobs(): int
    {
        return $this->pictureBlobs + $this->pdfBlobs + $this->officeBlobs + $this->textBlobs;
    }
}

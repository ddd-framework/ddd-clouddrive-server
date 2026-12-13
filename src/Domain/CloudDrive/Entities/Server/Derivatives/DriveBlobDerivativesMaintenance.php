<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Derivatives;

use DDD\Domain\Base\Entities\ValueObject;

/** What one maintenance run did with the derivatives ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService::runMaintenance()}) */
class DriveBlobDerivativesMaintenance extends ValueObject
{
    /** @var int Blobs gone or no longer released whose derivatives were deleted */
    public int $deletedBlobs = 0;

    /** @var int Blobs whose waiting derivatives were sent again */
    public int $resentBlobs = 0;

    /** @var int Derivatives FAILED after their last attempt */
    public int $exhaustedRows = 0;

    /** @var int Released pictures, PDFs, text files and Office documents that got their derivatives requested */
    public int $backfilledBlobs = 0;

    /** @var int Derivatives FAILED `ATTEMPTS_EXHAUSTED` made again after `heal.retryPauseHours` (the cause was not the file) */
    public int $retriedRows = 0;

    /** @var int Derivatives the maintenance retried `heal.maxRetries` times: final, `RETRIES_EXHAUSTED` */
    public int $finalRows = 0;

    public function hasWork(): bool
    {
        return $this->deletedBlobs + $this->resentBlobs + $this->exhaustedRows + $this->backfilledBlobs + $this->retriedRows + $this->finalRows > 0;
    }
}

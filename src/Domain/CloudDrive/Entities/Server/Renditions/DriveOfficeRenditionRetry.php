<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One blob of `app:drive:renditions:retry-failed`: the reason of its rendition failure marker (null: none stored),
 * whether the marker was deleted, how many of its FAILED `OFFICE_UNCONVERTIBLE` derivatives went back to PENDING and
 * whether its derivative job was sent ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService::retryFailedOfficeRenditions()})
 */
class DriveOfficeRenditionRetry extends ValueObject
{
    public int $driveBlobId = 0;

    /** @var string|null The reason code of the failure marker found (CONVERSION, TIMEOUT, …), null without a marker */
    public ?string $markerReasonCode = null;

    public bool $isMarkerDeleted = false;

    /** @var int FAILED `OFFICE_UNCONVERTIBLE` derivatives reset to PENDING (in a dry run: that would be reset) */
    public int $resetDerivativeCount = 0;

    public bool $isJobRequested = false;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveBlobId);
    }
}

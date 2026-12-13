<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveScanLimitsService;

/** The scan limits without a database: the spaces' own largest `maxFileSizeBytes` is given, the kinds come from the settings */
class FixedSpacesDriveScanLimitsService extends DriveScanLimitsService
{
    public function __construct(public ?int $largestSpaceOwnMaxFileSizeBytes = null)
    {
    }

    public function findLargestSpaceOwnMaxFileSizeBytes(): ?int
    {
        return $this->largestSpaceOwnMaxFileSizeBytes;
    }
}

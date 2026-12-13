<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveScanLimitsService;

/** The scan limits with the largest accepted file given */
class FixedLargestFileDriveScanLimitsService extends DriveScanLimitsService
{
    public function __construct(public int $largestAcceptedFileBytes)
    {
    }

    public function findLargestAcceptedFileBytes(): int
    {
        return $this->largestAcceptedFileBytes;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;

/** Opens the capped object read of the ingest to a test */
class CappedReadDriveBlobsService extends DriveBlobsService
{
    public function saveObjectToFileUpToForTest(string $storageKey, string $filePath, int $maxBytes): ?int
    {
        return $this->saveObjectToFileUpTo($storageKey, $filePath, $maxBytes);
    }
}

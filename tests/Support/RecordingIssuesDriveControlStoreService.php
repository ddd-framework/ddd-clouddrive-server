<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;

/** The control store with its unavailable issues recorded instead of written to the issues log */
class RecordingIssuesDriveControlStoreService extends DriveControlStoreService
{
    /** @var DriveControlStoreUnavailableException[] */
    public array $writtenUnavailableIssues = [];

    protected function writeUnavailableIssue(DriveControlStoreUnavailableException $driveControlStoreUnavailableException): void
    {
        $this->writtenUnavailableIssues[] = $driveControlStoreUnavailableException;
    }
}

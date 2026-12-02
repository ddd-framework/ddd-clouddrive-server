<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveReconcileService;

/** The reconcile run with a progress line after every blob, so a test with a few blobs sees them */
class EveryBlobProgressDriveReconcileService extends DriveReconcileService
{
    public const int PROGRESS_EVERY_BLOBS = 1;
}

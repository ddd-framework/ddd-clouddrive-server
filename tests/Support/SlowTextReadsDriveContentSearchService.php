<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The content search reading its passages' texts through a given text service (a slow store) */
#[Exclude]
class SlowTextReadsDriveContentSearchService extends DriveContentSearchService
{
    public function __construct(public DriveDocumentTextService $slowDriveDocumentTextService)
    {
    }

    protected function getDriveDocumentTextService(): DriveDocumentTextService
    {
        return $this->slowDriveDocumentTextService;
    }
}

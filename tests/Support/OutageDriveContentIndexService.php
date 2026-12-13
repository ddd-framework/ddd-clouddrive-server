<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The index service of the suite with one {@see OutageDriveTextEmbedder} for every run (the test takes it down and up) */
#[Exclude]
class OutageDriveContentIndexService extends DriveContentIndexService
{
    public OutageDriveTextEmbedder $outageDriveTextEmbedder;

    public function __construct(int $dimensions = 64)
    {
        $this->outageDriveTextEmbedder = new OutageDriveTextEmbedder($dimensions);
    }

    public function createTextEmbedder(?DriveContentIndexSettings $driveContentIndexSettings = null): ?DriveTextEmbedder
    {
        return $this->outageDriveTextEmbedder;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The index service of the suite with one {@see CountingDriveTextEmbedder} for every run (the test reads its texts) */
#[Exclude]
class EmbedCountingDriveContentIndexService extends DriveContentIndexService
{
    public CountingDriveTextEmbedder $countingDriveTextEmbedder;

    public function __construct(int $dimensions = 64)
    {
        $this->countingDriveTextEmbedder = new CountingDriveTextEmbedder($dimensions);
    }

    public function createTextEmbedder(?DriveContentIndexSettings $driveContentIndexSettings = null): ?DriveTextEmbedder
    {
        return $this->countingDriveTextEmbedder;
    }
}

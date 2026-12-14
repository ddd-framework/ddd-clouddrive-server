<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The index service of a unit test: one scripted search service, the provisioning and the reconcile counted (no database) */
#[Exclude]
class ProvisionRecordingDriveContentIndexService extends DriveContentIndexService
{
    public int $provisionTenantCount = 0;

    public int $reconcileCount = 0;

    public function __construct(public ScriptedCollectionDriveQdrantContentIndex $scriptedCollectionDriveQdrantContentIndex, public int $reconciledFileCount = 155)
    {
    }

    public function createContentIndex(?DriveContentIndexSettings $driveContentIndexSettings = null, float $timeoutSeconds = self::JOB_ENGINE_TIMEOUT_SECONDS): DriveContentIndex
    {
        return $this->scriptedCollectionDriveQdrantContentIndex;
    }

    public function provisionTenant(): int
    {
        $this->provisionTenantCount++;
        $this->createContentIndex()->provisionCollection($this->getSettings()->dimensions);
        return 0;
    }

    public function reconcile(array $driveSpaceIds = []): int
    {
        $this->reconcileCount++;
        return $this->reconciledFileCount;
    }
}

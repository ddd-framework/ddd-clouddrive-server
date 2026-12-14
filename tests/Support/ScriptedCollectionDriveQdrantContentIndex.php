<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The search service of a unit test without a Qdrant: its collection is missing (null), exists with a size, or the
 * engine does not answer; a creation is counted and may be refused (a key without the right to create collections)
 */
#[Exclude]
class ScriptedCollectionDriveQdrantContentIndex extends DriveQdrantContentIndex
{
    public ?int $collectionDenseDimensions = null;

    public bool $isEngineDown = false;

    public bool $isProvisionRefused = false;

    public int $provisionCount = 0;

    public function __construct(string $tenantId = 'tenant-test')
    {
        parent::__construct('http://127.0.0.1:9', null, 'drive_' . str_replace('-', '_', $tenantId) . '_a', $tenantId);
    }

    public function isAvailable(): bool
    {
        return !$this->isEngineDown && $this->collectionDenseDimensions !== null;
    }

    public function findCollectionDenseDimensions(): ?int
    {
        if ($this->isEngineDown) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, 'the search service does not answer (test)');
        }
        return $this->collectionDenseDimensions;
    }

    public function provisionCollection(int $dimensions): void
    {
        $this->provisionCount++;
        if ($this->isEngineDown || $this->isProvisionRefused) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, 'PUT /collections answered 403 (test)');
        }
        $this->collectionDenseDimensions ??= $dimensions;
    }

    public function dropCollection(): void
    {
        throw new LogicException('the maintenance never drops a collection');
    }
}

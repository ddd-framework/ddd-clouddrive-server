<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A store that answers the first state of the content index self-healing ever written, whatever was written after it
 * (a cache or a lagging replica in front of a bucket); every other key as written
 */
#[Exclude]
class StaleStateReadingObjectStorage extends FilesystemObjectStorage
{
    public ?string $firstWrittenStateJson = null;

    public function putObject(string $key, string $content, ?string $contentType = null): void
    {
        if ($key === DriveIndexHealingService::STATE_STORAGE_KEY && $this->firstWrittenStateJson === null) {
            $this->firstWrittenStateJson = $content;
        }
        parent::putObject($key, $content, $contentType);
    }

    public function getObjectContent(string $key): ?string
    {
        if ($key === DriveIndexHealingService::STATE_STORAGE_KEY && $this->firstWrittenStateJson !== null) {
            return $this->firstWrittenStateJson;
        }
        return parent::getObjectContent($key);
    }
}

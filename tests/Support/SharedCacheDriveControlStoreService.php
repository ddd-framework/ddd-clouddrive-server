<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Cache\Cache;

/** The control store service of one worker of a pool whose workers share the given cache */
class SharedCacheDriveControlStoreService extends DriveControlStoreService
{
    public function __construct(protected Cache $sharedCache)
    {
    }

    protected function getCache(): Cache
    {
        return $this->sharedCache;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use Doctrine\DBAL\Connection;

/**
 * The control store as if it lived on another PostgreSQL server than the application's connections: every connection
 * but the store's own answers another server identity (the suite has one server only).
 */
class OtherServerDriveControlStoreService extends DriveControlStoreService
{
    public function findServerIdentity(Connection $connection): ?string
    {
        $serverIdentity = parent::findServerIdentity($connection);
        return $connection === $this->getConnection() || $serverIdentity === null ? $serverIdentity : 'other-' . $serverIdentity;
    }
}

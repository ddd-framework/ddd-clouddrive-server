<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use Doctrine\DBAL\Connection;

/** Exposes the lease connection of {@see DriveOperationsService} to a test */
class LeaseConnectionProbeDriveOperationsService extends DriveOperationsService
{
    public function setLeaseConnectionForTest(Connection $connection, ?string $scopeKey): void
    {
        $this->leaseConnection = $connection;
        $this->leaseConnectionScopeKey = $scopeKey;
    }

    public function findLeaseConnectionForTest(): ?Connection
    {
        return $this->leaseConnection;
    }

    public function getLeaseConnectionForTest(): Connection
    {
        return $this->getLeaseConnection();
    }
}

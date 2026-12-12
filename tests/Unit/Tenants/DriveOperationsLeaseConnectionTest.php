<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Tests\CloudDriveServer\Support\LeaseConnectionProbeDriveOperationsService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/** The lease connection of the operations never outlives its database scope (review finding: A's connection for B) */
class DriveOperationsLeaseConnectionTest extends TestCase
{
    public function testLeaseConnectionOfAnotherScopeIsClosedAndNotUsed(): void
    {
        $driveOperationsService = new LeaseConnectionProbeDriveOperationsService();
        $connectionOfTenantA = $this->createMock(Connection::class);
        $connectionOfTenantA->expects($this->once())->method('close');
        $driveOperationsService->setLeaseConnectionForTest($connectionOfTenantA, 'T_TENANT_A@generation-1');

        $this->assertNotSame($connectionOfTenantA, $driveOperationsService->getLeaseConnectionForTest());
    }

    public function testNewJobClosesTheLeaseConnection(): void
    {
        $driveOperationsService = new LeaseConnectionProbeDriveOperationsService();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('close');
        $driveOperationsService->setLeaseConnectionForTest($connection, null);
        $driveOperationsService->resetWorkerStateForNewJob();

        $this->assertNull($driveOperationsService->findLeaseConnectionForTest());
    }
}

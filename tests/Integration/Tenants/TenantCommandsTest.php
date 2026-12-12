<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;

/**
 * The commands that work on a tenant's job table run on that tenant's database (review finding): `schema:apply`
 * creates the table there, `discard-failed` reads and deletes the tenant's failed rows, never the other tenant's.
 */
class TenantCommandsTest extends MultiTenantApiTestCase
{
    public function testSchemaApplyCreatesTheJobTableInTheTenantsDatabase(): void
    {
        $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement('DROP TABLE ' . DriveDoctrineTransportFactory::TABLE_NAME));
        $process = $this->runConsole(['app:drive:schema:apply', '--tenant=tenant-a', '--no-ansi']);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(0, $this->countRows('tenant-a', 'drive_failed'), 'the job table exists again');
    }

    public function testDiscardFailedWorksOnTheTenantsOwnRows(): void
    {
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'INSERT INTO ' . DriveDoctrineTransportFactory::TABLE_NAME . ' (body, headers, queue_name, created_at, available_at) VALUES (?, ?, ?, pg_catalog.now(), pg_catalog.now())',
                ['{}', '{}', 'drive_failed']
            ));
        }
        $process = $this->runConsole(['app:drive:queue:discard-failed', '--tenant=tenant-a', '--all', '--deleteUnverified', '--no-ansi']);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(0, $this->countRows('tenant-a', 'drive_failed'), 'tenant-a\'s failed row is gone');
        $this->assertSame(1, $this->countRows('tenant-b', 'drive_failed'), 'tenant-b\'s is untouched');
    }

    protected function countRows(string $tenantId, string $queueName): int
    {
        return (int)$this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            [$queueName]
        ));
    }
}

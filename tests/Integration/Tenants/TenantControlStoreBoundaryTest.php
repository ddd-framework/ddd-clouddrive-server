<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The control store's trust boundary in multi-tenant mode (§3.3.16, review finding): there is no platform application
 * connection; each tenant's own roles are checked when a process first enters it, and a tenant whose role can write
 * the store is not served while the others are and jobs keep being admitted.
 */
class TenantControlStoreBoundaryTest extends MultiTenantApiTestCase
{
    public function testTheStoreIsAvailableWithoutAPlatformDatabase(): void
    {
        $driveControlStoreService = $this->getTenantControlStoreService();
        $driveControlStoreService->forgetAvailability();
        $this->assertTrue($driveControlStoreService->isAvailable(), 'no DEFAULT database is configured in multi-tenant mode');
    }

    public function testAStoreWithoutTheTenantTablesIsNotAvailableInMultiTenantMode(): void
    {
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('ALTER TABLE ' . static::$controlSchemaName . '.tenant_breakers RENAME TO tenant_breakers_away');
        try {
            $driveControlStoreService = $this->getTenantControlStoreService();
            $driveControlStoreService->forgetAvailability();
            $this->assertFalse($driveControlStoreService->isAvailable(), 'the breakers are part of the store in multi-tenant mode');
        } finally {
            $superuserConnection->executeStatement('ALTER TABLE ' . static::$controlSchemaName . '.tenant_breakers_away RENAME TO tenant_breakers');
            $superuserConnection->close();
            $this->getTenantControlStoreService()->forgetAvailability();
        }
    }

    /** @return array<string, string[]> */
    public static function provideControlStoreTableNames(): array
    {
        return ['leases' => ['leases'], 'tenant_breakers' => ['tenant_breakers'], 'tenant_queues' => ['tenant_queues'], 'tenant_databases' => ['tenant_databases']];
    }

    #[DataProvider('provideControlStoreTableNames')]
    public function testATenantWhoseRoleCanWriteTheControlStoreIsNotServed(string $tableName): void
    {
        $roleName = static::getTenantRoleName('tenant-b');
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('GRANT USAGE ON SCHEMA ' . static::$controlSchemaName . ' TO ' . $roleName);
        $superuserConnection->executeStatement('GRANT INSERT ON ' . static::$controlSchemaName . '.' . $tableName . ' TO ' . $roleName);
        try {
            $driveTenantContextService = DriveTenantContextService::instance();
            try {
                $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-b'));
                $this->fail('a tenant whose role can write the control store was served');
            } catch (DriveTenantUnavailableException) {
                $this->assertNull($driveTenantContextService->getActiveTenant());
            }
            $this->assertSame(503, $this->callAs('tenant-b', 'GET', '/api/drive/spaces', null, static::systemClaims())->getStatusCode());
            $this->createSpaceAs('tenant-a', 'still-served');
        } finally {
            $superuserConnection->executeStatement('REVOKE ALL ON ' . static::$controlSchemaName . '.' . $tableName . ' FROM ' . $roleName);
            $superuserConnection->executeStatement('REVOKE USAGE ON SCHEMA ' . static::$controlSchemaName . ' FROM ' . $roleName);
            $superuserConnection->close();
        }
    }
}

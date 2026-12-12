<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;

/**
 * B-D5 (review finding): two entries whose configured hosts differ but reach the same database pass the fingerprint
 * check; the server-side identity (`system_identifier`, database OID) held in the control store refuses the second.
 */
class TenantDatabaseIdentityTest extends ServerApiTestCase
{
    protected TenantFileFixture $tenantFileFixture;

    /** @var array<string, string|false> */
    protected array $controlStoreEnvironmentBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->isDatabaseIdentityAssumedVerified = false;
        // the control store on its own credentials (multi-tenant mode refuses the platform database variables)
        foreach (['HOST' => '127.0.0.1', 'PORT' => (getenv(ServerTestEnvironment::POSTGRES_PORT_VARIABLE) ?: ServerTestEnvironment::DEFAULT_POSTGRES_PORT), 'DATABASE' => 'ddd_clouddrive_server_test', 'USER' => 'postgres', 'PASSWORD' => 'ddd-clouddrive-server-test'] as $suffix => $value) {
            $variableName = DriveControlStoreService::ENV_PREFIX . $suffix;
            $this->controlStoreEnvironmentBefore[$variableName] = $_ENV[$variableName] ?? false;
            $_ENV[$variableName] = $_SERVER[$variableName] = $value;
        }
        $this->getDriveControlStoreService()->resetConnection();
        $this->getDriveControlStoreService()->applySchema();
        $this->getDriveControlStoreService()->getConnection()->executeStatement(
            'DELETE FROM ' . $this->getDriveControlStoreService()->getSchemaName() . ".tenant_databases WHERE tenant_id IN ('tenant-a', 'tenant-b')"
        );
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        foreach ($this->controlStoreEnvironmentBefore as $variableName => $value) {
            if ($value === false) {
                unset($_ENV[$variableName], $_SERVER[$variableName]);
            } else {
                $_ENV[$variableName] = $_SERVER[$variableName] = $value;
            }
        }
        $this->getDriveControlStoreService()->resetConnection();
        parent::tearDown();
    }

    public function testAnAliasOfAnotherTenantsDatabaseIsRefused(): void
    {
        $databaseValues = ['port' => (getenv(ServerTestEnvironment::POSTGRES_PORT_VARIABLE) ?: ServerTestEnvironment::DEFAULT_POSTGRES_PORT), 'database' => 'ddd_clouddrive_server_test', 'user' => 'postgres', 'password' => 'ddd-clouddrive-server-test'];
        $this->tenantFileFixture->addTenant('tenant-a', ['host' => '127.0.0.1'] + $databaseValues);
        $this->tenantFileFixture->addTenant('tenant-b', ['host' => 'localhost'] + $databaseValues);
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        $registry = $driveTenantContextService->getRegistry();
        $this->assertSame(['tenant-a', 'tenant-b'], $registry->tenants->getIds(), 'the configured names differ: both pass the loader');

        $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-a'));
        $this->assertSame('tenant-a', $driveTenantContextService->getActiveTenant()?->id);
        $driveTenantContextService->leaveTenant();

        try {
            $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-b'));
            $this->fail('the second tenant on the same database was served');
        } catch (DriveTenantUnavailableException) {
            $this->assertNull($driveTenantContextService->getActiveTenant());
        }
        // tenant-a keeps being served
        $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-a'));
        $driveTenantContextService->leaveTenant();
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }
}

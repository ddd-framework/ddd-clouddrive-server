<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantControlStoreTestTrait;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;

/**
 * B-D5 (review finding): two entries whose configured hosts differ but reach the same database pass the fingerprint
 * check; the server-side identity (`system_identifier`, database OID) held in the control store refuses the second.
 */
class TenantDatabaseIdentityTest extends ServerApiTestCase
{
    use TenantControlStoreTestTrait;

    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->isDatabaseIdentityAssumedVerified = false;
        $this->installTenantControlStore(['tenant-a', 'tenant-b']);
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        $this->uninstallTenantControlStore();
        parent::tearDown();
    }

    public function testAnAliasOfAnotherTenantsDatabaseIsRefused(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', static::buildTestDatabaseValues('127.0.0.1'));
        $this->tenantFileFixture->addTenant('tenant-b', static::buildTestDatabaseValues('localhost'));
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
}

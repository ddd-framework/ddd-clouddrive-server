<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveServiceCredentials;
use DDD\Tests\CloudDriveServer\Support\InMemorySharedStateDriveTenantRegistryLoader;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * Reloads across requests and secret rotations (review findings): the last good registry stays for every following
 * request of a web pool; an entry whose secrets stop matching keeps its previous generation; an entry that never
 * matched answers 503, not 401.
 */
class DriveTenantRegistryReloadTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        InMemorySharedStateDriveTenantRegistryLoader::$sharedStatesByKey = [];
    }

    protected function tearDown(): void
    {
        InMemorySharedStateDriveTenantRegistryLoader::endRequest();
        $this->tenantFileFixture->uninstall();
    }

    public function testBrokenFileKeepsTheLastGoodRegistryForTheNextRequests(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $tenantsFilePath = $this->tenantFileFixture->install();
        $now = time();
        $this->assertSame(['tenant-a'], InMemorySharedStateDriveTenantRegistryLoader::getCurrentRegistry($now)->tenants->getIds());
        InMemorySharedStateDriveTenantRegistryLoader::endRequest();

        file_put_contents($tenantsFilePath, '{"broken":');
        foreach ([$now + 1, $now + 60, $now + 600] as $requestTime) {
            $driveTenantRegistry = InMemorySharedStateDriveTenantRegistryLoader::getCurrentRegistry($requestTime);
            $this->assertNull($driveTenantRegistry->loadError);
            $this->assertSame(['tenant-a'], $driveTenantRegistry->tenants->getIds(), 'every following request keeps the last good registry');
            InMemorySharedStateDriveTenantRegistryLoader::endRequest();
        }
    }

    public function testMismatchOnReloadKeepsThePreviousGeneration(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->install();
        $now = time();
        $before = DriveTenantRegistryLoader::getCurrentRegistry($now)->findServedTenant('tenant-a');
        $this->assertNotNull($before);

        // the secret volume changed before the tenant file
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'db/database', 'db_tenant_a_moved');
        $after = DriveTenantRegistryLoader::getCurrentRegistry($now + 10);
        $this->assertSame($before->generation, $after->findServedTenant('tenant-a')?->generation, 'the previous generation is kept');
        $this->assertSame($now + 10, $after->findBindingMismatchSince('tenant-a'));
        $this->assertNotNull($after->findServedTenant('tenant-b'));

        $later = DriveTenantRegistryLoader::getCurrentRegistry($now + 200);
        $this->assertSame($now + 10, $later->findBindingMismatchSince('tenant-a'), 'the mismatch keeps its first time');
        $this->assertSame(['tenant-a'], $later->findTenantIdsWithBindingMismatchOlderThan(DriveTenantRegistryLoader::BINDING_MISMATCH_ALERT_SECONDS, $now + 200));
    }

    public function testEntryThatNeverMatchedAnswersUnavailable(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'db/database', 'db_tenant_a_moved');
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertNull(DriveTenantRegistryLoader::getCurrentRegistry()->findServedTenant('tenant-a'));

        $this->expectException(DriveTenantUnavailableException::class);
        DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $credentialA);
    }
}

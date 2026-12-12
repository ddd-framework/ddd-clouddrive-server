<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\DriveMetricsController;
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
        $tenantAUpSamples = array_values(array_filter((new \ReflectionMethod(DriveMetricsController::class, 'buildTenantUpSamples'))->invoke(null, $after, []), static fn (array $sample): bool => $sample[0]['tenant'] === 'tenant-a'));
        $this->assertSame([[['tenant' => 'tenant-a'], 1]], $tenantAUpSamples, 'served on its retained generation: one drive_tenant_up sample, up');

        $later = DriveTenantRegistryLoader::getCurrentRegistry($now + 200);
        $this->assertSame($now + 10, $later->findBindingMismatchSince('tenant-a'), 'the mismatch keeps its first time');
        $this->assertSame(['tenant-a'], $later->findTenantIdsWithBindingMismatchOlderThan(DriveTenantRegistryLoader::BINDING_MISMATCH_ALERT_SECONDS, $now + 200));
    }

    public function testADisabledEntryIsNotServedByItsPreviousGeneration(): void
    {
        $tenantsFilePath = $this->installWithMismatchOfTenantA();
        $this->tenantFileFixture->entriesById['tenant-a']['enabled'] = false;
        file_put_contents($tenantsFilePath, $this->tenantFileFixture->buildFileContent());
        $after = DriveTenantRegistryLoader::getCurrentRegistry(time() + 10);
        $this->assertNull($after->findServedTenant('tenant-a'), 'a disable is never overruled by a kept generation');
        $this->assertNotNull($after->findServedTenant('tenant-b'));
    }

    public function testAPreviousGenerationOnTheBucketOfANewEntryIsNotKept(): void
    {
        $tenantsFilePath = $this->installWithMismatchOfTenantA();
        $this->tenantFileFixture->addTenant('tenant-c', [], ['bucket' => 'b-tenant-a', 'accessKeyId' => 'kc', 'secretAccessKey' => 'sc']);
        $this->tenantFileFixture->entriesById['tenant-c']['resourceFingerprints']['bucket'] = $this->tenantFileFixture->entriesById['tenant-a']['resourceFingerprints']['bucket'];
        file_put_contents($tenantsFilePath, $this->tenantFileFixture->buildFileContent());
        $after = DriveTenantRegistryLoader::getCurrentRegistry(time() + 10);
        $this->assertNull($after->findServedTenant('tenant-a'), 'two tenants on one bucket never serve together');
        $this->assertNotNull($after->findServedTenant('tenant-c'), 'the new file wins');
    }

    public function testAPreviousGenerationWithTheHostOfANewEntryIsNotKept(): void
    {
        $tenantsFilePath = $this->installWithMismatchOfTenantA();
        $this->tenantFileFixture->addTenant('tenant-c', [], [], 'host-tenant-a');
        file_put_contents($tenantsFilePath, $this->tenantFileFixture->buildFileContent());
        $after = DriveTenantRegistryLoader::getCurrentRegistry(time() + 10);
        $this->assertNull($after->findServedTenant('tenant-a'), 'one hostId resolves to one tenant');
        $this->assertNotNull($after->findServedTenant('tenant-c'));
    }

    public function testAPreviousGenerationThatWouldOverbookTheConsumersIsNotKept(): void
    {
        $tenantsFilePath = $this->installWithMismatchOfTenantA(['web' => ['reserved' => 2, 'burst' => 6], 'drive_ingest' => ['reserved' => 1, 'burst' => 2]]);
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->entriesById['tenant-c']['shares']['drive_ingest'] = ['reserved' => 2, 'burst' => 2];
        file_put_contents($tenantsFilePath, $this->tenantFileFixture->buildFileContent());
        $after = DriveTenantRegistryLoader::getCurrentRegistry(time() + 10);
        $this->assertNotNull($after->findServedTenant('tenant-c'));
        $this->assertNull($after->findServedTenant('tenant-a'), 'Σ reserved ≤ consumers − 1 holds with the kept generations too');
    }

    /**
     * tenant-a and tenant-b served, then tenant-a's secret volume changes before the file (its generation would be kept)
     *
     * @param array<string, array<string, int>>|null $sharesOfTenantA
     */
    protected function installWithMismatchOfTenantA(?array $sharesOfTenantA = null): string
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        if ($sharesOfTenantA !== null) {
            $this->tenantFileFixture->entriesById['tenant-a']['shares'] = $sharesOfTenantA;
        }
        $tenantsFilePath = $this->tenantFileFixture->install();
        $this->assertNotNull(DriveTenantRegistryLoader::getCurrentRegistry(time())->findServedTenant('tenant-a'));
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'db/database', 'db_tenant_a_moved');
        return $tenantsFilePath;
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

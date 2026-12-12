<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantStoragePrefix;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tenant's key prefix (`storage/prefix`): its strict form, its place in the bucket fingerprint (a tenant without one
 * keeps its fingerprint), an entry with a refused prefix is not served, two entries in one bucket stay refused whatever
 * their prefixes, and the tenant's store is built with it.
 */
class DriveTenantStoragePrefixTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function acceptedPrefixes(): array
    {
        return [
            'empty: no prefix' => ['', ''],
            'whitespace only: no prefix' => [" \n", ''],
            'one segment' => ['mgn', 'mgn/'],
            'with its slash' => ['mgn/', 'mgn/'],
            'two segments' => ['owner/drive-1.v2_x/', 'owner/drive-1.v2_x/'],
            'a trailing newline' => ["owner/drive\n", 'owner/drive/'],
        ];
    }

    #[DataProvider('acceptedPrefixes')]
    public function testAcceptedPrefixesAreNormalised(string $value, string $normalized): void
    {
        $this->assertNull(DriveTenantStoragePrefix::findProblem($value));
        $this->assertSame($normalized, DriveTenantStoragePrefix::normalize($value));
    }

    /** @return array<string, array{0: string}> */
    public static function refusedPrefixes(): array
    {
        return [
            'leading slash' => ['/mgn/'],
            'empty segment' => ['mgn//drive/'],
            'two trailing slashes' => ['mgn//'],
            'dot dot' => ['mgn/../other/'],
            'line feed before a slash' => ["mgn\n/rest/"],
            'dot' => ['./mgn/'],
            'hidden segment' => ['.mgn/'],
            'space' => ['my drive/'],
            'backslash' => ['mgn\\drive/'],
            'non-ascii' => ['märz/'],
            'percent' => ['mgn%2F/'],
            'too long' => [str_repeat('a', 60) . '/' . str_repeat('b', 60) . '/' . str_repeat('c', 60) . '/' . str_repeat('d', 60) . '/' . str_repeat('e', 20) . '/'],
            'too many segments' => ['a/b/c/d/e/f/g/h/i/'],
        ];
    }

    #[DataProvider('refusedPrefixes')]
    public function testOtherValuesAreRefused(string $value): void
    {
        $this->assertNotNull(DriveTenantStoragePrefix::findProblem($value));
    }

    public function testABucketFingerprintWithoutPrefixIsUnchanged(): void
    {
        $fingerprintKey = str_repeat('k', 32);
        $this->assertSame(
            DriveTenantFingerprints::buildFingerprint($fingerprintKey, 'bucket|https://s3.example.test|us-east-1|drive'),
            DriveTenantFingerprints::buildBucketFingerprint($fingerprintKey, 'https://s3.example.test', '', 'drive')
        );
        $withPrefix = DriveTenantFingerprints::buildBucketFingerprint($fingerprintKey, 'https://s3.example.test', '', 'drive', 'mgn');
        $this->assertNotSame(DriveTenantFingerprints::buildBucketFingerprint($fingerprintKey, 'https://s3.example.test', '', 'drive'), $withPrefix);
        $this->assertSame($withPrefix, DriveTenantFingerprints::buildBucketFingerprint($fingerprintKey, 'https://s3.example.test', '', 'drive', 'mgn/'), 'one prefix, one fingerprint');
    }

    public function testAnEntryWithARefusedPrefixIsNotServed(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', [], ['prefix' => '../escape/']);
        $this->tenantFileFixture->addTenant('tenant-b', [], ['prefix' => 'owner/drive/']);
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-b'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testAChangedPrefixNeedsANewFingerprint(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', [], ['prefix' => 'owner/drive/']);
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'storage/prefix', 'owner/other/');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame([], $registry->tenants->getIds(), 'another prefix is another store: never served on the old entry');
        $this->assertSame(DriveTenantRegistryLoader::REASON_SECRET_BINDING_MISMATCH, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testTwoEntriesInOneBucketStayRefusedWhateverTheirPrefixes(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', [], ['bucket' => 'shared-bucket', 'url' => 'https://s3.example.test', 'prefix' => 'owner/one/']);
        $this->tenantFileFixture->addTenant('tenant-b', [], ['bucket' => 'shared-bucket', 'url' => 'https://s3.example.test', 'prefix' => 'owner/two/']);
        $this->tenantFileFixture->addTenant('tenant-c', [], ['prefix' => 'owner/three/']);
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-c'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
    }

    public function testTheTenantsStoreIsBuiltWithItsPrefix(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', [], ['prefix' => 'owner/drive']);
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $prefixesByTenantId = [];
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant($tenantId));
            try {
                $prefixesByTenantId[$tenantId] = $driveBlobsService->getObjectStorageSettings()->prefix;
            } finally {
                $driveTenantContextService->abandonTenant();
            }
        }
        $this->assertSame(['tenant-a' => 'owner/drive/', 'tenant-b' => ''], $prefixesByTenantId);
    }
}

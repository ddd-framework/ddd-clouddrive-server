<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * The tenant file example of docs/operations.md › Tenants › The tenant file loads as documented (review finding: the
 * documented `contextPublicKeys` form was skipped as INVALID_ENTRY). Only the placeholders are filled in; the
 * structure is the documentation's.
 */
class DriveTenantFileExampleTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantFileFixture = new TenantFileFixture();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        parent::tearDown();
    }

    public function testTheDocumentedTenantFileLoads(): void
    {
        // the secrets of tenant-a as the example's entry needs them
        $this->tenantFileFixture->addTenant('tenant-a');
        $fixtureFingerprints = $this->tenantFileFixture->entriesById['tenant-a']['resourceFingerprints'];
        $exampleYaml = $this->readDocumentedExample();

        $filledYaml = (string)preg_replace_callback('/"<hex>"/', static fn (): string => '"' . hash('sha256', random_bytes(16)) . '"', $exampleYaml);
        $filledYaml = (string)preg_replace_callback(
            '/(database|directDatabase|bucket): "hmac:…"/u',
            static fn (array $matches): string => $matches[1] . ': "' . $fixtureFingerprints[$matches[1]] . '"',
            $filledYaml
        );
        $filledYaml = str_replace(
            ['"<key id>"', '"<Ed25519 public key, base64>"', '/var/run/tenant-secrets', '/var/run/platform-secrets'],
            ['"key-1"', '"' . base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())) . '"', $this->tenantFileFixture->secretsRoot, $this->tenantFileFixture->platformSecretsDirectory],
            $filledYaml
        );
        $this->assertStringNotContainsString('<', $filledYaml, 'every placeholder of the example is filled');

        $driveTenantRegistry = DriveTenantRegistryLoader::loadFromContent($filledYaml, 'tenants.yaml');
        $this->assertNull($driveTenantRegistry->loadError);
        $this->assertSame([], array_map(static fn ($skippedEntry): string => $skippedEntry->reason . ': ' . $skippedEntry->detail, $driveTenantRegistry->skippedEntries->getElements()));
        $this->assertSame(['tenant-a'], $driveTenantRegistry->tenants->getIds());
        $this->assertTrue(str_starts_with($fixtureFingerprints['directDatabase'], DriveTenantFingerprints::PREFIX));
    }

    protected function readDocumentedExample(): string
    {
        $operations = (string)file_get_contents(dirname(__DIR__, 3) . '/docs/operations.md');
        $sectionStart = strpos($operations, "### The tenant file\n");
        $this->assertNotFalse($sectionStart, 'the section exists');
        $this->assertSame(1, preg_match('/```yaml\n(.*?)```/s', substr($operations, $sectionStart), $matches), 'the section holds a YAML example');
        return $matches[1];
    }
}

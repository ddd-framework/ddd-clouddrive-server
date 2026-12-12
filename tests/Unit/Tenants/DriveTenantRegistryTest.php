<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;

/**
 * The tenant registry (plan §2, tests B-D1…B-D5, C-D5, P-D1, W-D1): per-entry skips, secret binding, conflicts
 * between entries, the reserved-share rules, credential resolution and reload.
 */
class DriveTenantRegistryTest extends TestCase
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

    public function testValidEntriesAreServedAndCredentialsResolveToExactlyOneTenant(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $credentialB = $this->tenantFileFixture->addTenant('tenant-b');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a', 'tenant-b'], $registry->tenants->getIds());
        $this->assertSame(0, $registry->skippedEntries->count());
        $this->assertSame('tenant-a', $registry->resolveCredential($credentialA)?->tenantId);
        $this->assertSame('host-tenant-a', $registry->resolveCredential($credentialA)?->hostId);
        $this->assertSame('tenant-b', $registry->resolveCredential($credentialB)?->tenantId);
        $this->assertNull($registry->resolveCredential('unknown-credential-of-no-tenant'));
        $this->assertSame('T_TENANT_A', $registry->findServedTenant('tenant-a')?->getScope());
        $this->assertNotSame($registry->findServedTenant('tenant-a')?->generation, $registry->findServedTenant('tenant-b')?->generation);
    }

    public function testInvalidEntryIsSkippedAndTheOthersAreServed(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $credentialB = $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->entriesById['tenant-b']['unknownField'] = true;
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_INVALID_ENTRY, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
        $this->assertNull($registry->resolveCredential($credentialB), 'a skipped entry\'s credential is unknown');
    }

    public function testIdRulesReservedAndRetiredIds(): void
    {
        foreach (['Tenant-A', '1tenant', 'tenant-', 'a', 'ten_ant', str_repeat('a', 41)] as $badId) {
            $this->assertSame(0, preg_match(DriveTenant::ID_PATTERN, $badId), $badId);
        }
        $this->tenantFileFixture->addTenant('bad_id');
        $this->tenantFileFixture->addTenant('default');
        $this->tenantFileFixture->addTenant('old-tenant');
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->platform['retiredTenantIds'] = ['old-tenant'];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_RESERVED_ID, $registry->skippedEntries->findReasonOfTenant('default'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_RETIRED_ID, $registry->skippedEntries->findReasonOfTenant('old-tenant'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_INVALID_ID, $registry->skippedEntries->findReasonOfTenant('#?'));
    }

    public function testDuplicateIdDisablesEveryEntryWithIt(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $entry = $this->tenantFileFixture->entriesById['tenant-a'];
        $this->tenantFileFixture->entriesById['tenant-a-copy'] = $entry;
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame([], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_DUPLICATE_ID, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testDuplicateCredentialHashIsDroppedFromBothEntries(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->entriesById['tenant-b']['hosts'][0]['keys'][] = ['kind' => 'NORMAL', 'sha256' => hash('sha256', $credentialA)];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a', 'tenant-b'], $registry->tenants->getIds(), 'both entries stay, the hash leaves both');
        $this->assertNull($registry->resolveCredential($credentialA));
        $this->assertSame('tenant-b', $registry->resolveCredential($this->tenantFileFixture->credentialsById['tenant-b'])?->tenantId);
    }

    public function testCredentialOfATenantAndThePlatformAuthenticatesNobody(): void
    {
        // review finding: a tenant hash copied into the platform credentials resolved as PLATFORM
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $platformCredential = 'platform-' . bin2hex(random_bytes(12));
        $this->tenantFileFixture->platform['credentials'] = [['sha256' => hash('sha256', $credentialA)], ['sha256' => hash('sha256', $platformCredential)]];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertNull($registry->resolveCredential($credentialA));
        $this->assertNotContains(hash('sha256', $credentialA), $registry->platform->credentialHashes);
        $this->assertTrue($registry->resolveCredential($platformCredential)?->isPlatform);
    }

    public function testDuplicateHostIdLeavesBothEntries(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', hostId: 'shared-host');
        $this->tenantFileFixture->addTenant('tenant-b', hostId: 'shared-host');
        $this->tenantFileFixture->addTenant('tenant-c');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-c'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_NO_HOST, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testCopyPastedEntryWithAnotherTenantsSecretsIsSkipped(): void
    {
        // B-D4: tenant-b's secret directory holds tenant-a's database secrets
        $this->tenantFileFixture->addTenant('tenant-a', ['database' => 'db_a']);
        $this->tenantFileFixture->addTenant('tenant-b', ['database' => 'db_a']);
        $this->tenantFileFixture->entriesById['tenant-b']['resourceFingerprints']['database']
            = DriveTenantFingerprints::buildDatabaseFingerprint($this->tenantFileFixture->fingerprintKey, '127.0.0.1', '5436', 'db_b');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_SECRET_BINDING_MISMATCH, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
    }

    public function testADirectHostThatIsNotTheEntrysIsSkipped(): void
    {
        // review finding: the direct host (schema, locks) was neither fingerprinted nor checked
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-b', 'db/directHost', 'other-cluster.internal');
        $withoutDirectFingerprint = $this->tenantFileFixture->entriesById['tenant-a'];
        unset($withoutDirectFingerprint['resourceFingerprints']['directDatabase']);
        $this->tenantFileFixture->entriesById['tenant-a'] = $withoutDirectFingerprint;
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame([], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_INVALID_ENTRY, $registry->skippedEntries->findReasonOfTenant('tenant-a'), 'the direct database fingerprint is required');
        $this->assertSame(DriveTenantRegistryLoader::REASON_SECRET_BINDING_MISMATCH, $registry->skippedEntries->findReasonOfTenant('tenant-b'), 'a direct host the entry does not name');
    }

    public function testWrongMarkerIsSkipped(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'tenant-id', 'tenant-b');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(DriveTenantRegistryLoader::REASON_SECRET_BINDING_MISMATCH, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testTwoEntriesOnOneDatabaseAreBothSkipped(): void
    {
        // B-D5: the same database fingerprint in two entries
        $this->tenantFileFixture->addTenant('tenant-a', ['database' => 'db_same']);
        $this->tenantFileFixture->addTenant('tenant-b', ['database' => 'db_same']);
        $this->tenantFileFixture->addTenant('tenant-c');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-c'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
    }

    public function testTwoSpellingsOfOneBucketAreBothSkipped(): void
    {
        // review finding: an omitted region is the client's default region, an endpoint with its default port and a
        // trailing slash is the same endpoint
        $this->tenantFileFixture->addTenant('tenant-a', [], ['bucket' => 'shared-bucket', 'url' => 'https://S3.Example.test:443/']);
        $this->tenantFileFixture->addTenant('tenant-b', [], ['bucket' => 'shared-bucket', 'url' => 'https://s3.example.test', 'region' => 'us-east-1']);
        $this->tenantFileFixture->addTenant('tenant-c');
        unlink($this->tenantFileFixture->secretsRoot . '/tenant-a/storage/region');
        $this->tenantFileFixture->entriesById['tenant-a']['resourceFingerprints']['bucket']
            = DriveTenantFingerprints::buildBucketFingerprint($this->tenantFileFixture->fingerprintKey, 'https://S3.Example.test:443/', '', 'shared-bucket');
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-c'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_SHARED_RESOURCE, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
    }

    public function testLegacyTokenWindowIsBoundedAndForOneEntryOnly(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->entriesById['tenant-a']['legacyTokenKeysUntil'] = time() + 3600;
        $this->tenantFileFixture->entriesById['tenant-b']['legacyTokenKeysUntil'] = time() + 3600;
        $this->tenantFileFixture->entriesById['tenant-c']['legacyTokenKeysUntil'] = time() + 400 * 86400;
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(DriveTenantRegistryLoader::REASON_INVALID_ENTRY, $registry->skippedEntries->findReasonOfTenant('tenant-c'), 'far beyond a transition');
        $this->assertNull($registry->findServedTenant('tenant-a')?->legacyTokenKeysUntil, 'two entries: none accepts the legacy keys');
        $this->assertNull($registry->findServedTenant('tenant-b')?->legacyTokenKeysUntil);
    }

    public function testSpaceKindsAndTypePoliciesHaveASchema(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->entriesById['tenant-a']['settings'] = ['spaceKinds' => ['project' => ['quotaBytes' => 1000, 'label' => 'Projects']], 'typePolicies' => ['default' => ['allowedFamilies' => ['PDF'], 'shared' => ['maxFileSizeBytes' => 10]]]];
        $this->tenantFileFixture->entriesById['tenant-b']['settings'] = ['spaceKinds' => ['project' => ['quotaBytes' => -1]]];
        $this->tenantFileFixture->entriesById['tenant-c']['settings'] = ['typePolicies' => ['default' => ['runs' => 'anything']]];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_SETTING_NOT_ALLOWED, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_SETTING_NOT_ALLOWED, $registry->skippedEntries->findReasonOfTenant('tenant-c'));
    }

    public function testRetiredCredentialSkipsTheEntry(): void
    {
        // W-D1
        $this->tenantFileFixture->addTenant('tenant-a', ['password' => 'old-password']);
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->entriesById['tenant-a']['retiredCredentialFingerprints']
            = [DriveTenantFingerprints::buildCredentialFingerprint($this->tenantFileFixture->fingerprintKey, 'old-password')];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-b'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_CREDENTIAL_RETIRED, $registry->skippedEntries->findReasonOfTenant('tenant-a'));
    }

    public function testSettingsOutsideTheAllowlistSkipTheEntry(): void
    {
        // C-D5 and P-D1
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->addTenant('tenant-c');
        $this->tenantFileFixture->entriesById['tenant-a']['settings'] = ['accessEventRetentionDays' => 30, 'spaceKinds' => ['x' => ['label' => '<?php system("id"); ?>']]];
        $this->tenantFileFixture->entriesById['tenant-b']['settings'] = ['malwareScanner' => 'none'];
        $this->tenantFileFixture->entriesById['tenant-c']['settings'] = ['accessEventRetentionDays' => 'thirty'];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a'], $registry->tenants->getIds());
        $this->assertSame(30, $registry->findServedTenant('tenant-a')?->getSettingOverride('accessEventRetentionDays'));
        $this->assertSame('<?php system("id"); ?>', $registry->findServedTenant('tenant-a')?->getSettingOverride('spaceKinds.x.label'), 'stored as data, never evaluated');
        $this->assertSame(DriveTenantRegistryLoader::REASON_SETTING_NOT_ALLOWED, $registry->skippedEntries->findReasonOfTenant('tenant-b'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_SETTING_NOT_ALLOWED, $registry->skippedEntries->findReasonOfTenant('tenant-c'));
    }

    public function testReservedSharesAboveConsumersMinusOneSkipInFileOrder(): void
    {
        // F-D5 reload part: drive_ingest has 3 consumers, so Σ reserved ≤ 2
        foreach (['tenant-a', 'tenant-b', 'tenant-c'] as $tenantId) {
            $this->tenantFileFixture->addTenant($tenantId);
            $this->tenantFileFixture->entriesById[$tenantId]['shares']['drive_ingest'] = ['reserved' => 1, 'burst' => 2];
        }
        $this->tenantFileFixture->addTenant('tenant-d');
        $this->tenantFileFixture->entriesById['tenant-d']['shares']['drive_ingest'] = ['reserved' => 0, 'burst' => 3];
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertSame(['tenant-a', 'tenant-b'], $registry->tenants->getIds());
        $this->assertSame(DriveTenantRegistryLoader::REASON_RESERVED_EXCEEDS_CONSUMERS, $registry->skippedEntries->findReasonOfTenant('tenant-c'));
        $this->assertSame(DriveTenantRegistryLoader::REASON_BURST_EXCEEDS_CONSUMERS, $registry->skippedEntries->findReasonOfTenant('tenant-d'));
    }

    public function testDisabledTenantIsRefusedLikeAnUnknownOne(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['enabled'] = false;
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());

        $this->assertNull($registry->resolveCredential($credentialA));
        $this->assertNull($registry->findServedTenant('tenant-a'));
    }

    public function testUnparsableFileAtStartServesNothingAndOnReloadKeepsTheLastGoodRegistry(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $filePath = $this->tenantFileFixture->install();
        $this->assertSame(['tenant-a'], DriveTenantRegistryLoader::getCurrentRegistry(1000)->tenants->getIds());

        file_put_contents($filePath, '{not json');
        $registryAfterBrokenReload = DriveTenantRegistryLoader::getCurrentRegistry(2000);
        $this->assertSame(['tenant-a'], $registryAfterBrokenReload->tenants->getIds(), 'a broken reload keeps the last good file');
        $this->assertSame('tenant-a', $registryAfterBrokenReload->resolveCredential($credentialA)?->tenantId);

        DriveTenantRegistryLoader::forgetCurrentRegistry();
        $registryAtStart = DriveTenantRegistryLoader::getCurrentRegistry(3000);
        $this->assertSame([], $registryAtStart->tenants->getIds(), 'a broken file at start serves zero tenants');
        $this->assertNotNull($registryAtStart->loadError);
    }

    public function testSecretRotationIsANewGeneration(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->install();
        $generationBefore = DriveTenantRegistryLoader::getCurrentRegistry(1000)->findServedTenant('tenant-a')?->generation;
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-a', 'db/password', 'rotated-password');
        $this->assertSame($generationBefore, DriveTenantRegistryLoader::getCurrentRegistry(1001)->findServedTenant('tenant-a')?->generation, 'within the interval nothing is reread');
        $generationAfter = DriveTenantRegistryLoader::getCurrentRegistry(1010)->findServedTenant('tenant-a')?->generation;

        $this->assertNotNull($generationAfter);
        $this->assertNotSame($generationBefore, $generationAfter);
    }

    public function testRegistryHoldsNoSecretValue(): void
    {
        // C-D13: what the registry keeps (and could be cached anywhere) has hashes, paths and digests only
        $this->tenantFileFixture->addTenant('tenant-a', ['password' => 'database-password-value'], ['secretAccessKey' => 'storage-secret-value']);
        $registry = DriveTenantRegistryLoader::loadFromContent($this->tenantFileFixture->buildFileContent());
        $dump = print_r($registry, true);

        $this->assertStringNotContainsString('database-password-value', $dump);
        $this->assertStringNotContainsString('storage-secret-value', $dump);
    }

    public function testYamlFileIsReadAsDataOnly(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $yaml = \Symfony\Component\Yaml\Yaml::dump(json_decode($this->tenantFileFixture->buildFileContent(), true), 8);
        $this->assertSame(['tenant-a'], DriveTenantRegistryLoader::loadFromContent($yaml, 'tenants.yaml')->tenants->getIds());

        $objectYaml = "apiVersion: clouddrive.tenants/v1\ntenants: !php/object 'O:8:\"stdClass\":0:{}'\n";
        $this->assertNotNull(DriveTenantRegistryLoader::loadFromContent($objectYaml, 'tenants.yaml')->loadError);
    }
}

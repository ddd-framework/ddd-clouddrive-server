<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;

/**
 * A tenant file with its secret directories in a temp directory (no real secret: every value is generated per test).
 * Each tenant gets the secret files of docs/operations.md › Tenants (database, storage, queue key, `tenant-id`) and an
 * entry whose fingerprints match them; a test then breaks what it checks.
 */
class TenantFileFixture
{
    public string $rootDirectory;

    public string $secretsRoot;

    public string $platformSecretsDirectory;

    public string $fingerprintKey;

    /** @var array<string, array<string, mixed>> entries by tenant id (fixture data of the test) */
    public array $entriesById = [];

    /** @var array<string, mixed> */
    public array $platform = [];

    /** @var array<string, string> the plain credentials by tenant id (the hash goes into the file) */
    public array $credentialsById = [];

    /** {@see setVerifiedDatabaseIdentityTenantKeys()} */
    public bool $isDatabaseIdentityAssumedVerified = true;

    protected bool $isMultiTenantProcessInstalled = false;

    public function __construct()
    {
        $this->rootDirectory = sys_get_temp_dir() . '/drive-tenants-' . bin2hex(random_bytes(6));
        $this->secretsRoot = $this->rootDirectory . '/tenant-secrets';
        $this->platformSecretsDirectory = $this->rootDirectory . '/platform-secrets';
        mkdir($this->secretsRoot, 0700, true);
        mkdir($this->platformSecretsDirectory, 0700, true);
        $this->fingerprintKey = bin2hex(random_bytes(24));
        file_put_contents($this->platformSecretsDirectory . '/' . DriveTenantFingerprints::FINGERPRINT_KEY_FILE, $this->fingerprintKey);
        file_put_contents($this->platformSecretsDirectory . '/token-signing-keys', base64_encode(random_bytes(32)));
        $this->platform = [
            'consumers' => ['drive_ingest' => 3, 'drive_ingest_bulk' => 2, 'drive_render' => 2, 'drive_transfer' => 2],
            'webSlots' => 14,
            'secretsRoot' => $this->secretsRoot,
            'platformSecretsDirectory' => $this->platformSecretsDirectory,
        ];
    }

    /**
     * Adds a tenant with its secret files.
     *
     * @param array<string, string> $databaseValues host, port, database, user, password, directHost, directPort
     * @param array<string, string> $storageValues url, region, bucket, accessKeyId, secretAccessKey, pathStyle, prefix (optional)
     * @return string the tenant's NORMAL credential
     */
    public function addTenant(string $tenantId, array $databaseValues = [], array $storageValues = [], ?string $hostId = null): string
    {
        $databaseValues += [
            'host' => '127.0.0.1',
            'port' => ServerTestEnvironment::getPostgresPort(),
            'database' => 'db_' . str_replace('-', '_', $tenantId),
            'user' => 'r_' . str_replace('-', '_', $tenantId),
            'password' => bin2hex(random_bytes(8)),
        ];
        $databaseValues += ['directHost' => $databaseValues['host'], 'directPort' => $databaseValues['port']];
        $storageValues += [
            'url' => 'http://127.0.0.1:' . (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3_PORT') ?: '9215'),
            'region' => 'us-east-1',
            'bucket' => 'b-' . $tenantId,
            'accessKeyId' => 'k' . bin2hex(random_bytes(6)),
            'secretAccessKey' => bin2hex(random_bytes(12)),
            'pathStyle' => 'true',
        ];
        $secretDirectory = $this->secretsRoot . '/' . $tenantId;
        foreach ($databaseValues as $name => $value) {
            $this->writeSecretFile($secretDirectory, 'db/' . $name, $value);
        }
        foreach ($storageValues as $name => $value) {
            $this->writeSecretFile($secretDirectory, 'storage/' . $name, $value);
        }
        $this->writeSecretFile($secretDirectory, 'queue/signingKey', base64_encode(random_bytes(32)));
        $this->writeSecretFile($secretDirectory, 'tenant-id', $tenantId . "\n");
        $credential = 'cred-' . $tenantId . '-' . bin2hex(random_bytes(12));
        $this->credentialsById[$tenantId] = $credential;
        $this->entriesById[$tenantId] = [
            'id' => $tenantId,
            'hosts' => [[
                'hostId' => $hostId ?? 'host-' . $tenantId,
                'keys' => [['kind' => 'NORMAL', 'sha256' => hash('sha256', $credential)]],
                'contextPublicKeys' => [],
            ]],
            'shares' => ['web' => ['reserved' => 2, 'burst' => 6], 'drive_ingest' => ['reserved' => 0, 'burst' => 2]],
            'resourceFingerprints' => [
                'database' => DriveTenantFingerprints::buildDatabaseFingerprint($this->fingerprintKey, $databaseValues['host'], $databaseValues['port'], $databaseValues['database']),
                'directDatabase' => DriveTenantFingerprints::buildDirectDatabaseFingerprint($this->fingerprintKey, $databaseValues['directHost'], $databaseValues['directPort'], $databaseValues['database']),
                'bucket' => DriveTenantFingerprints::buildBucketFingerprint($this->fingerprintKey, $storageValues['url'], $storageValues['region'], $storageValues['bucket'], $storageValues['prefix'] ?? ''),
            ],
        ];
        return $credential;
    }

    public function writeSecretFile(string $secretDirectory, string $fileName, string $value): void
    {
        $filePath = $secretDirectory . '/' . $fileName;
        if (!is_dir(dirname($filePath))) {
            mkdir(dirname($filePath), 0700, true);
        }
        file_put_contents($filePath, $value);
    }

    public function buildFileContent(): string
    {
        return (string)json_encode([
            'apiVersion' => DriveTenantRegistryLoader::API_VERSION,
            'platform' => $this->platform,
            'tenants' => array_values($this->entriesById),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /** Writes the file and points the process at it (multi-tenant mode); returns its path */
    public function install(): string
    {
        $filePath = $this->rootDirectory . '/tenants.json';
        file_put_contents($filePath, $this->buildFileContent());
        putenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME . '=' . $filePath);
        $_ENV[DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME] = $_SERVER[DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME] = $filePath;
        DriveTenantRegistryLoader::forgetCurrentRegistry();
        if ($this->isMultiTenantProcessInstalled && $this->isDatabaseIdentityAssumedVerified) {
            $verifiedKeysProperty = new \ReflectionProperty(DriveTenantContextService::class, 'verifiedDatabaseIdentityTenantKeys');
            $verifiedTenantKeys = (array)$verifiedKeysProperty->getValue(DriveTenantContextService::instance());
            foreach (DriveTenantRegistryLoader::getCurrentRegistry()->tenants->getElements() as $driveTenant) {
                $verifiedTenantKeys[] = $driveTenant->id . '@' . $driveTenant->generation;
            }
            $this->setVerifiedDatabaseIdentityTenantKeys($verifiedTenantKeys);
        }
        return $filePath;
    }

    /** @var array<string, string> the single-tenant variables put aside by {@see installMultiTenantProcess()} */
    protected array $setAsideEnvironmentValues = [];

    /** @var array<string, string> the same variables of the process environment (getenv), restored only where they were */
    protected array $setAsideProcessEnvironmentValues = [];

    /**
     * Installs the file and makes this process a multi-tenant one: `requireActiveScope` on, the single-tenant variables
     * (database, credentials, context keys, token secrets) put aside until {@see uninstall()}.
     */
    public function installMultiTenantProcess(): string
    {
        foreach (DriveTenantContextService::REFUSED_ENVIRONMENT_VARIABLES as $variableName) {
            $processValue = getenv($variableName);
            if (is_string($processValue)) {
                $this->setAsideProcessEnvironmentValues[$variableName] = $processValue;
            }
            $value = $_ENV[$variableName] ?? $_SERVER[$variableName] ?? null;
            if (is_string($value)) {
                $this->setAsideEnvironmentValues[$variableName] = $value;
            }
            putenv($variableName);
            unset($_ENV[$variableName], $_SERVER[$variableName]);
        }
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        $this->isMultiTenantProcessInstalled = true;
        return $this->install();
    }

    /**
     * Unit tests reach no tenant database: the server-side identity check of the first entry (a database query) is
     * taken as passed for the tenants installed. Integration tests set this false and run the real check.
     *
     * @param string[] $tenantKeys
     */
    public function setVerifiedDatabaseIdentityTenantKeys(array $tenantKeys): void
    {
        $verifiedKeysProperty = new \ReflectionProperty(DriveTenantContextService::class, 'verifiedDatabaseIdentityTenantKeys');
        $verifiedKeysProperty->setValue(DriveTenantContextService::instance(), array_values($tenantKeys));
    }

    /** Back to single-tenant mode and removes the files */
    public function uninstall(): void
    {
        DriveTenantContextService::instance()->abandonTenant();
        $this->setVerifiedDatabaseIdentityTenantKeys([]);
        $this->isMultiTenantProcessInstalled = false;
        foreach ($this->setAsideEnvironmentValues as $variableName => $value) {
            $_ENV[$variableName] = $_SERVER[$variableName] = $value;
        }
        foreach ($this->setAsideProcessEnvironmentValues as $variableName => $value) {
            putenv($variableName . '=' . $value);
        }
        $this->setAsideEnvironmentValues = [];
        $this->setAsideProcessEnvironmentValues = [];
        Config::resetSettingOverridesForTest();
        // the suite's own settings stay (its scanner)
        ServerTestEnvironment::overrideSettings();
        putenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME);
        unset($_ENV[DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME], $_SERVER[DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME]);
        DriveTenantRegistryLoader::forgetCurrentRegistry();
        exec('rm -rf ' . escapeshellarg($this->rootDirectory));
    }
}

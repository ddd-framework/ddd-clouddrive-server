<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveStoreProbeService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\Libs\Config;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The service in multi-tenant mode through the reference kernel (plan §7.1): every tenant of {@see getTenantIds()} with
 * its own login role and database on the test PostgreSQL, its own bucket on the test S3 store (SeaweedFS), its own host
 * (`host-<tenant>`, the suite's context key) and credentials; the control store on a role of its own; the server
 * identity and trust boundary checks run for real. Skipped without DDD_CLOUDDRIVE_SERVER_TEST_DB=1 and
 * DDD_CLOUDDRIVE_SERVER_TEST_S3=1.
 */
abstract class MultiTenantApiTestCase extends ServerApiTestCase
{
    use TenantControlStoreTestTrait;

    /** The stage of the suite and its consumers (app/config/app/@stages/test-multi-tenant) */
    public const string STAGE = 'test-multi-tenant';

    public const string S3_ACCESS_KEY = 'ddd-clouddrive-test';

    public const string S3_SECRET_KEY = 'ddd-clouddrive-test-secret';

    protected TenantFileFixture $tenantFileFixture;

    /** @var array<string, string> the TRANSFER credential of each tenant */
    protected array $transferCredentialsById = [];

    /** @return string[] */
    protected function getTenantIds(): array
    {
        return ['tenant-a', 'tenant-b'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3') !== '1') {
            $this->markTestSkipped('Needs the S3 store of tests/Integration/docker-compose.yml (profile store) and DDD_CLOUDDRIVE_SERVER_TEST_S3=1.');
        }
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->isDatabaseIdentityAssumedVerified = false;
        $this->installTenantControlStore($this->getTenantIds());
        $publicKey = base64_encode(sodium_crypto_sign_publickey_from_secretkey(ServerTestEnvironment::getSigningSecretKey()));
        foreach ($this->getTenantIds() as $tenantId) {
            $bucket = static::getTenantBucket($tenantId);
            static::ensureBucket($bucket);
            $this->tenantFileFixture->addTenant($tenantId, static::buildTestDatabaseValues('127.0.0.1', $tenantId), [
                'url' => static::getS3Endpoint(),
                'region' => 'us-east-1',
                'bucket' => $bucket,
                'accessKeyId' => self::S3_ACCESS_KEY,
                'secretAccessKey' => self::S3_SECRET_KEY,
                'pathStyle' => 'true',
            ] + (static::getTenantStoragePrefix($tenantId) !== '' ? ['prefix' => static::getTenantStoragePrefix($tenantId)] : []), static::getHostId($tenantId));
            $transferCredential = 'cred-transfer-' . $tenantId . '-' . bin2hex(random_bytes(12));
            $this->transferCredentialsById[$tenantId] = $transferCredential;
            $this->tenantFileFixture->entriesById[$tenantId]['hosts'][0]['keys'][] = ['kind' => 'TRANSFER', 'sha256' => hash('sha256', $transferCredential)];
            $this->tenantFileFixture->entriesById[$tenantId]['hosts'][0]['contextPublicKeys'] = [['kid' => ServerTestEnvironment::KEY_ID, 'key' => $publicKey]];
        }
        $this->adjustTenantFile($this->tenantFileFixture);
        // the tenant databases are prepared: from here on every database access needs a tenant (as in the consumers)
        Config::setStage(self::STAGE);
        $this->tenantFileFixture->installMultiTenantProcess();
    }

    protected function tearDown(): void
    {
        if (isset($this->tenantFileFixture)) {
            $this->tenantFileFixture->uninstall();
            $this->uninstallTenantControlStore();
            Config::setStage(ServerTestEnvironment::STAGE);
        }
        parent::tearDown();
    }

    /** A test's own shares, platform numbers, … before the tenant file is written */
    protected function adjustTenantFile(TenantFileFixture $tenantFileFixture): void
    {
    }

    public static function getHostId(string $tenantId): string
    {
        return 'host-' . $tenantId;
    }

    /** The tenant's key prefix in its bucket (`storage/prefix`); '' = none */
    public static function getTenantStoragePrefix(string $tenantId): string
    {
        return '';
    }

    public static function getTenantBucket(string $tenantId): string
    {
        return 'drive-mt-' . $tenantId;
    }

    public static function getS3Endpoint(): string
    {
        return 'http://127.0.0.1:' . (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3_PORT') ?: '9215');
    }

    public static function ensureBucket(string $bucket): void
    {
        $s3Client = DriveStoreProbeService::createS3Client(static::buildBucketSettings($bucket));
        try {
            $s3Client->createBucket(['Bucket' => $bucket])->resolve();
        } catch (Throwable) {
            // it exists already
        }
    }

    public static function buildBucketSettings(string $bucket): ObjectStorageSettings
    {
        return new ObjectStorageSettings(
            name: 'mt-test',
            driver: ObjectStorageSettings::DRIVER_S3,
            endpoint: static::getS3Endpoint(),
            bucket: $bucket,
            accessKey: self::S3_ACCESS_KEY,
            secretKey: self::S3_SECRET_KEY,
            pathStyle: true,
        );
    }

    /** Whether the tenant's bucket holds an object under the key */
    public static function hasObjectInBucket(string $tenantId, string $storageKey): bool
    {
        $s3Client = DriveStoreProbeService::createS3Client(static::buildBucketSettings(static::getTenantBucket($tenantId)));
        try {
            $s3Client->headObject(['Bucket' => static::getTenantBucket($tenantId), 'Key' => $storageKey])->resolve();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A call of a tenant: its credential, a context signed for its host
     *
     * @param array<string, mixed>|string|null $body
     * @param array<string, mixed>|null $claims
     * @param array<string, string> $headers
     */
    public function callAs(string $tenantId, string $method, string $path, array|string|null $body = null, ?array $claims = null, ?string $operationKey = null, array $headers = [], ?string $credential = null): Response
    {
        if ($claims !== null) {
            $claims += ['iss' => static::getHostId($tenantId)];
        }
        return $this->callApi($method, $path, $body, $claims, $operationKey, $headers, $credential ?? $this->tenantFileFixture->credentialsById[$tenantId]);
    }

    /** A byte route call of a tenant */
    public function callBytesAs(string $tenantId, string $method, string $path, ?string $body = null, array $headers = []): Response
    {
        return $this->callBytes($method, $path, $body, $headers, $this->tenantFileFixture->credentialsById[$tenantId]);
    }

    /** @return array<string, mixed> the space created by the tenant's SYSTEM caller */
    public function createSpaceAs(string $tenantId, string $spaceKey): array
    {
        $response = $this->callAs($tenantId, 'PUT', '/api/drive/system/spaces/keys/' . rawurlencode($spaceKey), [
            'spaceKind' => 'default',
            'audience' => 'INTERNAL',
            'title' => 'Space ' . $spaceKey,
            'scopeKeys' => [],
        ], static::systemClaims(), 'create-' . $spaceKey);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return static::json($response)['driveSpace'];
    }

    /** @return array<string, mixed> the node of a file the tenant's SYSTEM caller uploaded */
    public function uploadFileAs(string $tenantId, int $driveSpaceId, string $name, string $content, ?int $scanWaitSeconds = null): array
    {
        $claims = static::systemClaims();
        $reservation = $this->callAs($tenantId, 'POST', '/api/drive/spaces/' . $driveSpaceId . '/uploads', [
            'sizeBytes' => strlen($content),
            'contentType' => 'text/plain',
            'fileName' => $name,
        ], $claims, 'reserve-' . $tenantId . '-' . $name);
        $this->assertSame(200, $reservation->getStatusCode(), (string)$reservation->getContent());
        $reservationData = static::json($reservation)['reservation'];
        if (!($reservationData['isContentKnown'] ?? false)) {
            $put = $this->callBytesAs($tenantId, 'PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservationData['uploadToken'], 'Content-Type' => 'application/octet-stream']);
            $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        }
        $complete = $this->callAs($tenantId, 'POST', '/api/drive/uploads/' . (int)$reservationData['driveBlobId'] . '/complete', ['name' => $name, ...($scanWaitSeconds !== null ? ['scanWaitSeconds' => $scanWaitSeconds] : [])], $claims, 'complete-' . $tenantId . '-' . $name);
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
        return static::json($complete);
    }

    /**
     * `messenger:consume` of a queue as its own process (a consumer pod's worker) in multi-tenant mode: the tenant file,
     * the control store and the stage of this suite; it ends after `$limit` messages or `$timeLimitSeconds`. Answers the
     * process (ended).
     */
    public function runConsumer(string $queueName, int $limit, int $timeLimitSeconds = 20): Process
    {
        return $this->runConsole(['messenger:consume', $queueName, '--limit=' . $limit, '--time-limit=' . $timeLimitSeconds, '--no-ansi', '-vv'], $timeLimitSeconds + 60);
    }

    /**
     * A console command as its own process in multi-tenant mode (the tenant file, the control store and the stage of
     * this suite, no platform database). Answers the process (ended).
     *
     * @param string[] $arguments
     */
    public function runConsole(array $arguments, int $timeoutSeconds = 120): Process
    {
        $process = $this->createConsoleProcess($arguments, $timeoutSeconds);
        $process->run();
        return $process;
    }

    /** A consumer started in the background (the caller waits for it) */
    public function startConsumer(string $queueName, int $limit, int $timeLimitSeconds = 20): Process
    {
        $process = $this->createConsoleProcess(['messenger:consume', $queueName, '--limit=' . $limit, '--time-limit=' . $timeLimitSeconds, '--no-ansi', '-vv'], $timeLimitSeconds + 60);
        $process->start();
        return $process;
    }

    /**
     * The service as a web process of its own (PHP's built-in server on the front controller, the environment of
     * {@see createConsoleProcess()}): a call through it can be cut off by killing the process. Answers the started
     * server and its base URL; the caller stops it.
     *
     * @return array{0: Process, 1: string}
     */
    public function startWebProcess(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);
        $consoleProcess = $this->createConsoleProcess([], 60);
        $webProcess = new Process([PHP_BINARY, '-d', 'memory_limit=1G', '-S', '127.0.0.1:' . $port, dirname(__DIR__, 2) . '/app/public/index.php'], dirname(__DIR__, 2) . '/app/public', $consoleProcess->getEnv(), null, null);
        $webProcess->start();
        $startedAt = microtime(true);
        while (@fsockopen('127.0.0.1', $port) === false && microtime(true) - $startedAt < 10) {
            usleep(100000);
        }
        return [$webProcess, 'http://127.0.0.1:' . $port];
    }

    /**
     * A call of a tenant sent through `curl` to a web process of its own ({@see startWebProcess()}), started in the
     * background: the same request {@see callAs()} sends in process
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $claims
     */
    public function startCallAsThroughWebProcess(string $baseUrl, string $tenantId, string $method, string $path, ?array $body, array $claims, string $operationKey): Process
    {
        $claims += ['iss' => static::getHostId($tenantId)];
        return new Process([
            'curl', '-s', '-X', $method, $baseUrl . $path,
            '-H', 'Content-Type: application/json',
            '-H', 'Accept: application/json',
            '-H', 'Authorization: Bearer ' . $this->tenantFileFixture->credentialsById[$tenantId],
            '-H', 'X-Drive-Context: ' . static::signContext($method, (string)parse_url($path, PHP_URL_PATH), $claims),
            '-H', 'X-Drive-Operation-Key: ' . $operationKey,
            '--data-binary', (string)json_encode($body),
        ], null, null, null, 120);
    }

    /** @param string[] $arguments */
    protected function createConsoleProcess(array $arguments, int $timeoutSeconds): Process
    {
        $environment = ['APP_STAGE' => self::STAGE];
        foreach ($_ENV as $variableName => $value) {
            if (is_string($value)) {
                $environment[$variableName] ??= $value;
            }
        }
        foreach (DriveTenantContextService::REFUSED_ENVIRONMENT_VARIABLES as $refusedVariableName) {
            $environment[$refusedVariableName] = false;
        }
        return new Process([PHP_BINARY, '-d', 'memory_limit=1G', dirname(__DIR__, 2) . '/app/bin/console', ...$arguments], null, $environment, null, $timeoutSeconds);
    }

    /** Runs a closure inside a tenant (its database, store and keys) and leaves it */
    public function runInTenant(string $tenantId, callable $work): mixed
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant($tenantId));
        try {
            return $work();
        } finally {
            $driveTenantContextService->abandonTenant();
        }
    }
}

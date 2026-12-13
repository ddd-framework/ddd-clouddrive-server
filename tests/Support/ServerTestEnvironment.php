<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Infrastructure\Libs\Config;

/**
 * The environment of the test kernel, set by `tests/bootstrap.php`; no committed env file carries it. Every
 * key-shaped value is generated per process or obviously fake. Without {@see self::DATABASE_VARIABLE} the run has no
 * database: no test outside tests/Integration opens a connection and every database test skips itself.
 */
class ServerTestEnvironment
{
    public const string NOT_A_SECRET = 'test-not-a-secret';

    /** `1` turns the database tests on (the throwaway PostgreSQL of tests/Integration/docker-compose.yml) */
    public const string DATABASE_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_DB';

    public const string POSTGRES_PORT_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT';

    public const string DEFAULT_POSTGRES_PORT = '5436';

    /**
     * The port of the database server itself, past any pooler (the direct host of named locks, index builds, schema
     * applies): through PgBouncer (`DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT=5437`) it stays the server's
     */
    public const string POSTGRES_DIRECT_PORT_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_PG_DIRECT_PORT';

    /** The port of the test pooler (profile `pooler` of tests/Integration/docker-compose.yml) */
    public const string POOLER_PORT_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_POOLER_PORT';

    public const string DEFAULT_POOLER_PORT = '5437';

    /** The stage of the suites (APP_STAGE): the reference kernel's `app/config/app/@stages/test` */
    public const string STAGE = 'test';

    /** The stage of a suite's worker process: the stage `test` with the ingest in a worker */
    public const string ASYNC_INGEST_STAGE = 'test-async-ingest';

    /** The host deployment of the test credentials and contexts */
    public const string HOST_ID = 'test-host';

    public const string KEY_ID = 'test-key-1';

    /** The drive store's prefix in the suite (another workspace's objects lie beside it; the stage file `test`) */
    public const string STORE_PREFIX = 'ws-a';

    public const string NORMAL_CREDENTIAL = 'test-credential-normal';

    public const string READ_ONLY_CREDENTIAL = 'test-credential-read-only';

    /** The credential of a second host deployment (a token of the first host is refused with it) */
    public const string OTHER_HOST_ID = 'other-host';

    public const string OTHER_HOST_CREDENTIAL = 'test-credential-other-host';

    /** @var string|null The Ed25519 secret key of this process (generated once) */
    protected static ?string $signingSecretKey = null;

    public static function apply(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        static::$signingSecretKey = sodium_crypto_sign_secretkey($keyPair);
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $values = [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            // the reference kernel's stage files of the suites (app/config/app/@stages/test): PostgreSQL proxies in
            // memory, a filesystem store, ingest and transfers inside the request
            'APP_STAGE' => self::STAGE,
            'PLATFORM_DB_DEFAULT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_PORT' => static::getPostgresPort(),
            'PLATFORM_DB_DEFAULT_DATABASE' => 'ddd_clouddrive_server_test',
            'PLATFORM_DB_DEFAULT_USER' => 'postgres',
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'ddd-clouddrive-server-test',
            'PLATFORM_DB_DEFAULT_SERVER_VERSION' => '18.0',
            'PLATFORM_DB_DEFAULT_DIRECT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_DIRECT_PORT' => static::getPostgresDirectPort(),
            'CLOUDDRIVE_SERVER_API_KEYS' => self::HOST_ID . ':NORMAL:' . hash('sha256', self::NORMAL_CREDENTIAL)
                . ',' . self::HOST_ID . ':READ_ONLY:' . hash('sha256', self::READ_ONLY_CREDENTIAL)
                . ',' . self::OTHER_HOST_ID . ':NORMAL:' . hash('sha256', self::OTHER_HOST_CREDENTIAL),
            'CLOUDDRIVE_CONTEXT_PUBLIC_KEYS' => self::HOST_ID . ':' . self::KEY_ID . ':' . base64_encode($publicKey),
            'CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS' => base64_encode(random_bytes(32)),
            'PLATFORM_STORAGE_CLOUDDRIVE_DIR' => sys_get_temp_dir() . '/ddd-clouddrive-server-test-store-' . getmypid(),
            'APP_SECRET' => 'test-app-secret-not-used-for-tokens',
        ];
        foreach ($values as $variableName => $value) {
            $processValue = getenv($variableName);
            $_SERVER[$variableName] = $_ENV[$variableName] = $processValue !== false && $processValue !== '' ? $processValue : $value;
        }
    }

    /** Stands in for the image's seccomp program of the sandbox on a host without it (unit tests remember the probe) */
    public const string PLACEHOLDER_SECCOMP_PROGRAM_PATH = __DIR__ . '/placeholder-seccomp-program.bpf';

    /**
     * The settings of the suite on top of the stage files, in this process only (a console the suite starts reads the
     * stage files): the suite's own scanner (CLEAN, the limit recorded like clamd's:
     * LimitReportingTestDriveMalwareScanner; clamd is an integration of the image), and on a host without the image's
     * seccomp program {@see PLACEHOLDER_SECCOMP_PROGRAM_PATH}
     */
    public static function overrideSettings(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.malwareScanner', LimitReportingTestDriveMalwareScanner::SCANNER_NAME);
        // the meaning floor is the shipped embedder's scale; the suite's fake embedder has its own (a test sets it)
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.qualityCut.meaningFloor', 0.0);
        // no longer first deadline for a cold model unless a test asks for it (the deadline tests time one attempt)
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningColdAfterIdleSeconds', 0);
        if (!is_readable(DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH)) {
            Config::overrideSettingForTest('CloudDrive.Server.settings.officeRenditions.sandboxSeccompProgramPath', self::PLACEHOLDER_SECCOMP_PROGRAM_PATH);
        }
    }

    public static function getSigningSecretKey(): string
    {
        return (string)static::$signingSecretKey;
    }

    public static function hasDatabase(): bool
    {
        return (getenv(self::DATABASE_VARIABLE) ?: ($_SERVER[self::DATABASE_VARIABLE] ?? '')) === '1';
    }

    public static function getPostgresPort(): string
    {
        return (string)(getenv(self::POSTGRES_PORT_VARIABLE) ?: self::DEFAULT_POSTGRES_PORT);
    }

    /** {@see POSTGRES_DIRECT_PORT_VARIABLE} */
    public static function getPostgresDirectPort(): string
    {
        $directPort = getenv(self::POSTGRES_DIRECT_PORT_VARIABLE);
        if ($directPort !== false && $directPort !== '') {
            return (string)$directPort;
        }
        // without a pooler in between the suite's port is the server's own; through the pooler the default server
        // (a run through the pooler on other ports names its server with the direct port variable)
        $postgresPort = static::getPostgresPort();
        return $postgresPort === static::getPoolerPort() ? self::DEFAULT_POSTGRES_PORT : $postgresPort;
    }

    /** {@see POOLER_PORT_VARIABLE} */
    public static function getPoolerPort(): string
    {
        return (string)(getenv(self::POOLER_PORT_VARIABLE) ?: self::DEFAULT_POOLER_PORT);
    }
}

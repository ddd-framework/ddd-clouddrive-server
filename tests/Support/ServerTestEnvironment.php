<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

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

    /** The host deployment of the test credentials and contexts */
    public const string HOST_ID = 'test-host';

    public const string KEY_ID = 'test-key-1';

    /** The drive store's prefix in the suite (another workspace's objects lie beside it) */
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
            'DB_DEFAULT_CONNECTION_DRIVER' => 'pdo_pgsql',
            'DB_DEFAULT_CONNECTION_HOST' => '127.0.0.1',
            'DB_DEFAULT_CONNECTION_HOST_PORT' => static::getPostgresPort(),
            'DB_DEFAULT_CONNECTION_DB_NAME' => 'ddd_clouddrive_server_test',
            'DB_DEFAULT_CONNECTION_USER' => 'postgres',
            'DB_DEFAULT_CONNECTION_PASSWORD' => 'ddd-clouddrive-server-test',
            'DB_DEFAULT_CONNECTION_DB_SERVER_VERSION' => '18.0',
            'DB_DEFAULT_DOCTRINE_PROXY_GENERATION_MODE' => 'AUTOGENERATE_EVAL',
            'DB_DEFAULT_DIRECT_HOST' => '127.0.0.1',
            'DB_DEFAULT_DIRECT_PORT' => static::getPostgresPort(),
            'DATABASE_TABLE_PREFIX' => '',
            'LAZYLOAD_DEFAULT_REPO_TYPE' => 'DB',
            'CLOUDDRIVE_SERVER_CREDENTIALS' => self::HOST_ID . ':NORMAL:' . hash('sha256', self::NORMAL_CREDENTIAL)
                . ',' . self::HOST_ID . ':READ_ONLY:' . hash('sha256', self::READ_ONLY_CREDENTIAL)
                . ',' . self::OTHER_HOST_ID . ':NORMAL:' . hash('sha256', self::OTHER_HOST_CREDENTIAL),
            'CLOUDDRIVE_SERVER_CONTEXT_KEYS' => self::HOST_ID . ':' . self::KEY_ID . ':' . base64_encode($publicKey),
            'CLOUDDRIVE_SERVER_TOKEN_SECRET' => base64_encode(random_bytes(32)),
            'OBJECT_STORAGE_CLOUDDRIVE_DRIVER' => 'filesystem',
            'OBJECT_STORAGE_CLOUDDRIVE_PATH' => sys_get_temp_dir() . '/ddd-clouddrive-server-test-store-' . getmypid(),
            // one bucket for several workspaces (dev): the service works below its prefix only
            'OBJECT_STORAGE_CLOUDDRIVE_PREFIX' => self::STORE_PREFIX,
            // the suite ingests inside the request and scans with its own scanner (CLEAN, the limit recorded like
            // clamd's: LimitReportingTestDriveMalwareScanner; clamd is an integration of the image)
            'CLOUDDRIVE_ASYNC_INGEST' => '0',
            'CLOUDDRIVE_ASYNC_TRANSFER' => '0',
            'CLOUDDRIVE_MALWARE_SCANNER' => LimitReportingTestDriveMalwareScanner::SCANNER_NAME,
            'APP_SECRET' => 'test-app-secret-not-used-for-tokens',
        ];
        foreach ($values as $variableName => $value) {
            $processValue = getenv($variableName);
            $_SERVER[$variableName] = $_ENV[$variableName] = $processValue !== false && $processValue !== '' ? $processValue : $value;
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

    protected static function getPostgresPort(): string
    {
        return (string)(getenv(self::POSTGRES_PORT_VARIABLE) ?: self::DEFAULT_POSTGRES_PORT);
    }
}

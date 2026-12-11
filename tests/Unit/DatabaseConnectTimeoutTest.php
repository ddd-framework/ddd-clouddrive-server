<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Libs\Config;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * H-D3 (1.1.0): a database that accepts the TCP connection and never answers (a silent listener; what a pooler in
 * PAUSE or a hung server looks like to the client) fails the connect within the 3 s connect timeout — for the default
 * scope (`Base.Database.scopes.DEFAULT.connectTimeoutSeconds` of the shipped config, through Core's driver) and for the
 * control store's own connection — instead of libpq's unbounded wait.
 */
class DatabaseConnectTimeoutTest extends TestCase
{
    /** @var resource|null */
    protected $silentListener = null;

    protected int $silentPort = 0;

    /** @var array<string, string|false> */
    protected array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is not loaded');
        }
        $silentListener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertIsResource($silentListener, (string)$errorMessage);
        $this->silentListener = $silentListener;
        $this->silentPort = (int)substr(strrchr((string)stream_socket_get_name($silentListener, false), ':'), 1);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnvironment as $name => $value) {
            if ($value === false) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
        if (is_resource($this->silentListener)) {
            fclose($this->silentListener);
        }
        parent::tearDown();
    }

    public function testTheDefaultScopeConnectTimeoutOfTheShippedConfigIsThreeSeconds(): void
    {
        $databaseSettings = require dirname(__DIR__, 2) . '/app/config/app/Base/Database.php';
        $this->assertSame(3, $databaseSettings['scopes']['DEFAULT']['connectTimeoutSeconds'] ?? null);
    }

    public function testCoresDriverGivesUpOnASilentListenerWithinTheConnectTimeout(): void
    {
        $connection = DriverManager::getConnection([
            'driverClass' => PdoPgSqlDriver::class,
            'host' => '127.0.0.1',
            'port' => $this->silentPort,
            'dbname' => 'none',
            'user' => 'none',
            'password' => 'none',
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => 3,
        ]);
        $this->assertConnectFailsWithinSeconds(static fn () => $connection->executeQuery('SELECT 1'), 6.0);
    }

    public function testTheControlStoreGivesUpOnASilentListenerWithinTheConnectTimeout(): void
    {
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'HOST' => '127.0.0.1',
            DriveControlStoreService::ENV_PREFIX . 'PORT' => (string)$this->silentPort,
            DriveControlStoreService::ENV_PREFIX . 'DATABASE' => 'none',
            DriveControlStoreService::ENV_PREFIX . 'USER' => 'none',
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'none',
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $this->assertTrue($driveControlStoreService->hasOwnCredentials());
        $this->assertConnectFailsWithinSeconds(static fn () => $driveControlStoreService->getConnection()->executeQuery('SELECT 1'), 6.0);
    }

    protected function assertConnectFailsWithinSeconds(callable $connect, float $maximumSeconds): void
    {
        $startedAt = microtime(true);
        $failure = null;
        try {
            $connect();
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }
        $elapsedSeconds = microtime(true) - $startedAt;
        $this->assertNotNull($failure, 'the silent listener never answers: the connect fails');
        $this->assertLessThan($maximumSeconds, $elapsedSeconds, 'failed after ' . round($elapsedSeconds, 1) . ' s');
        $this->assertGreaterThan(2.0, $elapsedSeconds, 'the failure is the timeout, not a refusal');
    }

    /**
     * @param array<string, string> $values
     */
    protected function setEnvironment(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->previousEnvironment[$name] = $_ENV[$name] ?? false;
            $_ENV[$name] = $value;
        }
        Config::getEnv(array_key_first($values));
    }
}

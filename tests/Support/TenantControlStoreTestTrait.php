<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Services\DDDService;

/**
 * The control store of a multi-tenant test on its own credentials (multi-tenant mode refuses the platform database
 * variables): the test PostgreSQL, the schema applied, the tenant rows of earlier runs removed.
 */
trait TenantControlStoreTestTrait
{
    /** @var array<string, string|false> */
    protected array $controlStoreEnvironmentBefore = [];

    /** @param string[] $tenantIds */
    protected function installTenantControlStore(array $tenantIds): void
    {
        foreach (['HOST' => '127.0.0.1', 'PORT' => static::getTestPostgresPort(), 'DATABASE' => 'ddd_clouddrive_server_test', 'USER' => 'postgres', 'PASSWORD' => 'ddd-clouddrive-server-test'] as $suffix => $value) {
            $variableName = DriveControlStoreService::ENV_PREFIX . $suffix;
            $this->controlStoreEnvironmentBefore[$variableName] = $_ENV[$variableName] ?? false;
            $_ENV[$variableName] = $_SERVER[$variableName] = $value;
        }
        $driveControlStoreService = $this->getTenantControlStoreService();
        $driveControlStoreService->resetConnection();
        $driveControlStoreService->applySchema();
        $schemaName = $driveControlStoreService->getSchemaName();
        foreach (['tenant_databases', 'tenant_breakers', 'tenant_queues'] as $tableName) {
            $driveControlStoreService->getConnection()->executeStatement(
                "DELETE FROM {$schemaName}.{$tableName} WHERE tenant_id = ANY(CAST(? AS text[]))",
                ['{' . implode(',', $tenantIds) . '}']
            );
        }
    }

    protected function uninstallTenantControlStore(): void
    {
        foreach ($this->controlStoreEnvironmentBefore as $variableName => $value) {
            if ($value === false) {
                unset($_ENV[$variableName], $_SERVER[$variableName]);
            } else {
                $_ENV[$variableName] = $_SERVER[$variableName] = $value;
            }
        }
        $this->controlStoreEnvironmentBefore = [];
        $this->getTenantControlStoreService()->resetConnection();
    }

    protected function getTenantControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }

    protected static function getTestPostgresPort(): string
    {
        return (string)(getenv(ServerTestEnvironment::POSTGRES_PORT_VARIABLE) ?: ServerTestEnvironment::DEFAULT_POSTGRES_PORT);
    }

    /** @return array<string, string> the database secret values of a tenant on the test PostgreSQL */
    protected static function buildTestDatabaseValues(string $host = '127.0.0.1'): array
    {
        return ['host' => $host, 'port' => static::getTestPostgresPort(), 'database' => 'ddd_clouddrive_server_test', 'user' => 'postgres', 'password' => 'ddd-clouddrive-server-test'];
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\Common\Services\EntityModelGeneratorService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\CloudDrive\DriveSchemaApply;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Multi-tenant integration tests on the test PostgreSQL, laid out as the operations guide asks (§3.3.18): the control
 * store in a schema of its own, created by a control role of its own; each tenant a login role of its own that owns
 * its own database (`ddd_cds_mt_<tenant>`), the drive tables in it, no right on the control store. Roles and databases
 * are created once and kept (a test empties the tenant tables instead).
 */
trait TenantControlStoreTestTrait
{
    /** @var array<string, string|false> */
    protected array $controlStoreEnvironmentBefore = [];

    /** @var string[] tenant ids whose database got its tables in this process */
    protected static array $preparedTenantDatabaseIds = [];

    public static string $controlRoleName = 'drive_mt_control_test';

    public static string $controlRolePassword = 'drive-mt-control-test';

    public static string $controlSchemaName = 'drive_control_mt_test';

    /** @param string[] $tenantIds */
    protected function installTenantControlStore(array $tenantIds): void
    {
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        static::ensureRole($superuserConnection, static::$controlRoleName, "LOGIN PASSWORD '" . static::$controlRolePassword . "' NOSUPERUSER NOCREATEROLE NOCREATEDB");
        $superuserConnection->executeStatement('GRANT CREATE ON DATABASE ddd_clouddrive_server_test TO ' . static::$controlRoleName);
        $superuserConnection->close();
        foreach (['HOST' => '127.0.0.1', 'PORT' => static::getTestPostgresPort(), 'DATABASE' => 'ddd_clouddrive_server_test', 'USER' => static::$controlRoleName, 'PASSWORD' => static::$controlRolePassword] as $suffix => $value) {
            $variableName = DriveControlStoreService::ENV_PREFIX . $suffix;
            $this->controlStoreEnvironmentBefore[$variableName] = $_ENV[$variableName] ?? false;
            $_ENV[$variableName] = $_SERVER[$variableName] = $value;
        }
        Config::overrideSettingForTest('CloudDrive.Server.settings.controlStore.schema', static::$controlSchemaName);
        $driveControlStoreService = $this->getTenantControlStoreService();
        $driveControlStoreService->resetConnection();
        $driveControlStoreService->forgetAvailability();
        $driveControlStoreService->applySchema();
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        $driveTenantBreakerService->forgetMirroredStates();
        // the tenants' rows of every table (a test starts without leases, deaths or hints of the one before)
        foreach ([...DriveControlStoreService::TABLE_NAMES, ...DriveControlStoreService::MULTI_TENANT_TABLE_NAMES] as $tableName) {
            if (in_array($tableName, ['heartbeats'], true)) {
                continue;
            }
            if ($tableName === 'maintenance_rounds') {
                // per command, not per tenant
                $driveControlStoreService->getConnection()->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.maintenance_rounds');
                continue;
            }
            $driveControlStoreService->getConnection()->executeStatement(
                'DELETE FROM ' . static::$controlSchemaName . ".{$tableName} WHERE tenant_id = ANY(CAST(? AS text[]))",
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
        $driveControlStoreService = $this->getTenantControlStoreService();
        $driveControlStoreService->resetConnection();
        $driveControlStoreService->forgetAvailability();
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

    public static function getTenantRoleName(string $tenantId): string
    {
        return 'drive_mt_' . str_replace('-', '_', $tenantId);
    }

    public static function getTenantDatabaseName(string $tenantId): string
    {
        return 'ddd_cds_mt_' . str_replace('-', '_', $tenantId);
    }

    /**
     * The database secret values of a tenant: its own role and database, created with the drive tables on first use
     * and emptied on every call. `$host` lets a test reach the same database under another name (an alias).
     *
     * @return array<string, string>
     */
    protected static function buildTestDatabaseValues(string $host = '127.0.0.1', string $tenantId = 'tenant-a'): array
    {
        static::prepareTenantDatabase($tenantId);
        return [
            'host' => $host,
            'port' => static::getTestPostgresPort(),
            'database' => static::getTenantDatabaseName($tenantId),
            'user' => static::getTenantRoleName($tenantId),
            'password' => 'drive-mt-' . $tenantId . '-test',
            // the direct host is the server itself, also when the suite runs through the pooler
            'directHost' => $host,
            'directPort' => ServerTestEnvironment::getPostgresDirectPort(),
        ];
    }

    /** Creates the tenant's role and database with the drive tables (once per process), then empties its tables */
    protected static function prepareTenantDatabase(string $tenantId): void
    {
        $roleName = static::getTenantRoleName($tenantId);
        $databaseName = static::getTenantDatabaseName($tenantId);
        if (!in_array($tenantId, static::$preparedTenantDatabaseIds, true) || !static::hasJobTable($databaseName)) {
            $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
            static::ensureRole($superuserConnection, $roleName, "LOGIN PASSWORD 'drive-mt-{$tenantId}-test' NOSUPERUSER NOCREATEROLE NOCREATEDB");
            if ($superuserConnection->fetchOne('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?', [$databaseName]) === false) {
                $superuserConnection->executeStatement("CREATE DATABASE {$databaseName} OWNER {$roleName}");
            }
            // §3.3.18: a tenant role reaches its own database only
            $superuserConnection->executeStatement("REVOKE CONNECT ON DATABASE {$databaseName} FROM PUBLIC");
            $superuserConnection->executeStatement("GRANT CONNECT ON DATABASE {$databaseName} TO {$roleName}");
            $superuserConnection->close();
            static::createDriveTables(static::openSuperuserConnection($databaseName), $roleName);
            static::$preparedTenantDatabaseIds[] = $tenantId;
        }
        $tenantConnection = static::openSuperuserConnection($databaseName);
        $tableNames = $tenantConnection->fetchFirstColumn("SELECT quote_ident(tablename) FROM pg_catalog.pg_tables WHERE schemaname = 'public'");
        if ($tableNames !== []) {
            $tenantConnection->executeStatement('TRUNCATE TABLE ' . implode(', ', $tableNames) . ' RESTART IDENTITY CASCADE');
        }
        $tenantConnection->close();
    }

    /** The drive tables as app:drive:schema:apply creates them, then handed to the tenant role */
    protected static function createDriveTables(Connection $connection, string $roleName): void
    {
        $sqlDialect = EntityManagerFactory::getDialect();
        $ddlRenderer = $sqlDialect->ddlRenderer();
        $ddlStatements = DriveSchemaApply::buildEnsureStatements($ddlRenderer->ensure());
        $databaseModels = EntityModelGeneratorService::filterOutExcludedTables(
            EntityModelGeneratorService::getDatabaseModels(null, filterOverriddenEntities: true)
        )->getElements();
        foreach ($databaseModels as $databaseModel) {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $sqlDialect->quote($databaseModel->sqlTableName) . ' CASCADE');
            $ddlStatements = $ddlStatements->withStatementsOf($ddlRenderer->renderCreate($databaseModel));
        }
        foreach ($ddlStatements->sortedByPhase()->getSqlList() as $sql) {
            $connection->executeStatement($sql);
        }
        $connection->executeStatement('DROP TABLE IF EXISTS ' . DriveDoctrineTransportFactory::TABLE_NAME . ' CASCADE');
        (new DriveDoctrineConnection([
            'table_name' => DriveDoctrineTransportFactory::TABLE_NAME,
            'queue_name' => 'default',
            'redeliver_timeout' => 3600,
            'auto_setup' => false,
        ], $connection))->setup();
        foreach ($connection->fetchFirstColumn("SELECT quote_ident(tablename) FROM pg_catalog.pg_tables WHERE schemaname = 'public'") as $tableName) {
            $connection->executeStatement("ALTER TABLE {$tableName} OWNER TO {$roleName}");
        }
        foreach ($connection->fetchFirstColumn("SELECT quote_ident(sequencename) FROM pg_catalog.pg_sequences WHERE schemaname = 'public'") as $sequenceName) {
            $connection->executeStatement("ALTER SEQUENCE {$sequenceName} OWNER TO {$roleName}");
        }
        // the framework's functions (ddd_now, …): the tenant role's, as when its own schema:apply created them
        $functionSignatures = $connection->fetchFirstColumn(
            "SELECT p.oid::regprocedure::text FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'public' AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e')"
        );
        foreach ($functionSignatures as $functionSignature) {
            $connection->executeStatement("ALTER FUNCTION {$functionSignature} OWNER TO {$roleName}");
        }
        $connection->close();
    }

    protected static function hasJobTable(string $databaseName): bool
    {
        $connection = static::openSuperuserConnection($databaseName);
        $hasJobTable = $connection->fetchOne('SELECT pg_catalog.to_regclass(?) IS NOT NULL', [DriveDoctrineTransportFactory::TABLE_NAME]);
        $connection->close();
        return (bool)$hasJobTable;
    }

    protected static function openSuperuserConnection(string $databaseName): Connection
    {
        return DriverManager::getConnection([
            'driverClass' => PdoPgSqlDriver::class,
            'host' => '127.0.0.1',
            'port' => (int)static::getTestPostgresPort(),
            'dbname' => $databaseName,
            'user' => 'postgres',
            'password' => 'ddd-clouddrive-server-test',
        ]);
    }

    protected static function ensureRole(Connection $superuserConnection, string $roleName, string $roleOptions): void
    {
        if ($superuserConnection->fetchOne('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?', [$roleName]) === false) {
            $superuserConnection->executeStatement("CREATE ROLE {$roleName} {$roleOptions}");
            return;
        }
        $superuserConnection->executeStatement("ALTER ROLE {$roleName} {$roleOptions}");
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Services\EntityModelGeneratorService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;

/**
 * The tables of the reference kernel in the throwaway PostgreSQL (tests/Integration/docker-compose.yml), created the
 * way `app:drive:schema:apply` creates them on a fresh database: Core's extensions and functions, every entity table
 * of the kernel without the excluded mirror tables, the Messenger table. {@see createOnce()} drops and creates once per
 * process; {@see emptyAllTables()} empties every table before a test.
 */
class ServerTestDatabaseSchema
{
    protected static bool $isCreated = false;

    /** @var string[] */
    protected static array $tableNames = [];

    public static function createOnce(): void
    {
        if (static::$isCreated) {
            return;
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $sqlDialect = EntityManagerFactory::getDialect();
        $databaseModels = EntityModelGeneratorService::filterOutExcludedTables(
            EntityModelGeneratorService::getDatabaseModels(null, filterOverriddenEntities: true)
        )->getElements();
        static::$tableNames = [DriveDoctrineTransportFactory::TABLE_NAME];
        foreach ($databaseModels as $databaseModel) {
            static::$tableNames[] = $databaseModel->sqlTableName;
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $sqlDialect->quote($databaseModel->sqlTableName) . ' CASCADE');
        }
        $connection->executeStatement('DROP TABLE IF EXISTS ' . DriveDoctrineTransportFactory::TABLE_NAME . ' CASCADE');
        $ddlRenderer = $sqlDialect->ddlRenderer();
        $ddlStatements = \DDD\Symfony\Commands\CloudDrive\DriveSchemaApply::buildEnsureStatements($ddlRenderer->ensure());
        foreach ($databaseModels as $databaseModel) {
            $ddlStatements = $ddlStatements->withStatementsOf($ddlRenderer->renderCreate($databaseModel));
        }
        foreach ($ddlStatements->sortedByPhase()->getSqlList() as $sql) {
            $connection->executeStatement($sql);
        }
        DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=default')->setup();
        static::recreateControlStore();
        static::$isCreated = true;
    }

    /** Drops and creates the job queue's control store (its own schema; app:drive:schema:apply creates it) */
    public static function recreateControlStore(): void
    {
        $driveControlStoreService = static::getDriveControlStoreService();
        $driveControlStoreService->getConnection()->executeStatement('DROP SCHEMA IF EXISTS "' . $driveControlStoreService->getSchemaName() . '" CASCADE');
        $driveControlStoreService->applySchema();
    }

    /** Drops the control store: the consumers fetch nothing (code before schema, fail closed) */
    public static function dropControlStore(): void
    {
        $driveControlStoreService = static::getDriveControlStoreService();
        $driveControlStoreService->getConnection()->executeStatement('DROP SCHEMA IF EXISTS "' . $driveControlStoreService->getSchemaName() . '" CASCADE');
        $driveControlStoreService->forgetAvailability();
    }

    public static function getDriveControlStoreService(): DriveControlStoreService
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        return $driveControlStoreService;
    }

    /** @return string[] */
    public static function getTableNames(): array
    {
        return static::$tableNames;
    }

    public static function emptyAllTables(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $sqlDialect = EntityManagerFactory::getDialect();
        $quotedTableNames = array_map(static fn(string $tableName): string => $sqlDialect->quote($tableName), static::$tableNames);
        if ($quotedTableNames !== []) {
            $connection->executeStatement('TRUNCATE TABLE ' . implode(', ', $quotedTableNames) . ' RESTART IDENTITY CASCADE');
        }
        $driveControlStoreService = static::getDriveControlStoreService();
        $driveControlStoreService->forgetAvailability();
        if ($driveControlStoreService->isAvailable()) {
            $controlSchema = '"' . $driveControlStoreService->getSchemaName() . '"';
            $driveControlStoreService->getConnection()->executeStatement('TRUNCATE TABLE ' . implode(', ', array_map(
                static fn(string $controlTableName): string => $controlSchema . '.' . $controlTableName,
                DriveControlStoreService::TABLE_NAMES
            )));
        }
    }
}

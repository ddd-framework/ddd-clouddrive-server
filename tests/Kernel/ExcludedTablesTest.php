<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\Base\Repo\DB\Database\Diff\DBTableDiff;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Services\DatabaseSchemaDiffService;
use DDD\Domain\Common\Services\EntityModelGeneratorService;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * The reference kernel's `config/app/Base/Repo/database.php` lists under `excludedTables` the entity classes whose
 * tables the service does not keep, so its schema diff, SQL create and copy to PostgreSQL never know them: the mirror
 * tables of connected drives (docs/api.md 3.2, they stay with the application) and the Core tables the service does
 * not use (accounts, roles, login tokens, crons, issues, encryption scopes, cache scope invalidations). A kernel built from this
 * package without the file would create them: this test guards the installation step.
 */
class ExcludedTablesTest extends TestCase
{
    public const array MIRROR_TABLES = ['DriveExternalSpaces', 'DriveExternalItems', 'DriveExternalRenditions'];

    /** The client's host tables (the host's outbox and its feed cursors): they live in the application's database */
    public const array HOST_TABLES = ['DriveOutboxEntries', 'DriveFeedConsumerCursors'];

    public const array UNUSED_CORE_TABLES = [
        'Roles', 'LoginTokens', 'Crons', 'CronExecutions', 'Issues', 'IssueGroups', 'IssuesJobStates', 'EncryptionScopes',
        'EncryptionScopePasswords', 'CacheScopeInvalidations', 'Accounts',
    ];

    /**
     * Every table of the service's schema: its own tables and the Core tables it keeps, worker monitoring (written only
     * with `Common.Workers` `enabled`). No account table: a space's owner is the opaque `ownerPrincipalKey`. A table a
     * new client or Core version brings fails {@see testTheTargetSchemaIsExactlyTheKeptTables()} until it is placed.
     */
    public const array KEPT_TABLES = [
        'DriveActivityEvents', 'DriveArchives', 'DriveBlobDerivatives', 'DriveBlobs', 'DriveCallContexts', 'DriveChangeEvents', 'DriveFileVersions', 'DriveIndexTasks', 'DriveNodes',
        'DriveOperations', 'DriveRestoreGenerations', 'DriveSpaceScopeKeys', 'DriveSpaces', 'DriveTransfers', 'DriveWorkingCopies',
        'DriveWorkingCopyEntries', 'WorkerMessageRuns', 'WorkerProcesses', 'WorkerStatBuckets', 'WorkerTransportSamples',
    ];

    public function testTheUnusedCoreTablesAreExcludedAndTheKeptOnesAreNot(): void
    {
        $excludedSqlTableNames = EntityModelGeneratorService::getExcludedSqlTableNames();
        foreach (self::UNUSED_CORE_TABLES as $unusedCoreTable) {
            $this->assertContains($unusedCoreTable, $excludedSqlTableNames);
        }
        foreach (self::KEPT_TABLES as $keptTable) {
            $this->assertFalse(EntityModelGeneratorService::isExcludedSqlTableName($keptTable), "$keptTable stays");
        }
    }

    public function testTheMirrorEntitiesAreListedAndTheirTablesExcluded(): void
    {
        foreach ([DriveExternalSpace::class, DriveExternalItem::class, DriveExternalRendition::class] as $mirrorEntityClass) {
            $this->assertTrue(class_exists($mirrorEntityClass), "$mirrorEntityClass exists in the client");
        }
        $excludedSqlTableNames = EntityModelGeneratorService::getExcludedSqlTableNames();
        foreach ([...self::MIRROR_TABLES, ...self::HOST_TABLES] as $mirrorTable) {
            $this->assertContains($mirrorTable, $excludedSqlTableNames);
            $this->assertTrue(EntityModelGeneratorService::isExcludedSqlTableName($mirrorTable));
        }
    }

    public function testTheTargetSchemaIsExactlyTheKeptTables(): void
    {
        $targetTables = [];
        foreach (EntityModelGeneratorService::filterOutExcludedTables(EntityModelGeneratorService::getDatabaseModels(null, filterOverriddenEntities: true))->getElements() as $databaseModel) {
            $targetTables[] = $databaseModel->sqlTableName;
        }
        $targetTables = array_values(array_unique($targetTables));
        sort($targetTables);
        $keptTables = self::KEPT_TABLES;
        sort($keptTables);
        $this->assertSame($keptTables, $targetTables);
    }

    public function testTheTargetSchemaHoldsNoExcludedTable(): void
    {
        $targetTables = [];
        foreach (EntityModelGeneratorService::filterOutExcludedTables(EntityModelGeneratorService::getDatabaseModels(null, filterOverriddenEntities: true))->getElements() as $databaseModel) {
            $targetTables[] = $databaseModel->sqlTableName;
        }
        foreach (self::KEPT_TABLES as $keptTable) {
            $this->assertContains($keptTable, $targetTables);
        }
        $this->assertSame([], array_values(array_intersect([...self::MIRROR_TABLES, ...self::HOST_TABLES, ...self::UNUSED_CORE_TABLES], $targetTables)));
    }

    /**
     * The live database holds mirror tables (an operator restored an application dump into the service's database):
     * the diff proposes neither to change nor to drop them, and the service's own tables are in sync.
     */
    public function testTheSchemaDiffDoesNotKnowTheMirrorTables(): void
    {
        if (!ServerTestEnvironment::hasDatabase()) {
            $this->markTestSkipped('The live diff needs the test PostgreSQL (DDD_CLOUDDRIVE_SERVER_TEST_DB=1).');
        }
        ServerTestDatabaseSchema::createOnce();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach (self::MIRROR_TABLES as $mirrorTable) {
            $connection->executeStatement('CREATE TABLE IF NOT EXISTS "' . $mirrorTable . '" ("id" BIGINT PRIMARY KEY, "stale" TEXT)');
        }
        try {
            $diffs = [];
            foreach ((new DatabaseSchemaDiffService())->computeDiffs()->getElements() as $dbTableDiff) {
                if ($dbTableDiff->changeType !== DBTableDiff::CHANGE_TYPE_NO_CHANGE) {
                    $diffs[] = $dbTableDiff->sqlTableName . ' ' . $dbTableDiff->changeType;
                }
            }
            $this->assertSame([], $diffs, 'the service\'s schema is in sync and the mirror tables are not part of the diff');
        } finally {
            foreach (self::MIRROR_TABLES as $mirrorTable) {
                $connection->executeStatement('DROP TABLE IF EXISTS "' . $mirrorTable . '"');
            }
        }
    }
}

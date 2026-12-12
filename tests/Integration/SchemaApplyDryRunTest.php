<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Symfony\Commands\CloudDrive\DriveSchemaApply;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * `app:drive:schema:apply --dryRun` on an EMPTY database (the first release of an environment): the diff needs the
 * collation `ddd_ci_ai` and the `ddd_*` functions, so the dry run creates them inside a transaction it rolls back. It
 * prints what would be created and leaves the database as empty as it found it. The console runs as its own process
 * against a database created for this test on the direct (non-pooled) port.
 */
class SchemaApplyDryRunTest extends TestCase
{
    public const string DATABASE_NAME = 'ddd_clouddrive_server_dry_run_test';

    protected function setUp(): void
    {
        if (!ServerTestEnvironment::hasDatabase()) {
            $this->markTestSkipped('Needs the test PostgreSQL (DDD_CLOUDDRIVE_SERVER_TEST_DB=1).');
        }
    }

    public function testTheDryRunOnAnEmptyDatabaseShowsTheSchemaAndCreatesNothing(): void
    {
        $serverConnection = $this->createDirectConnection('postgres');
        $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME);
        $serverConnection->executeStatement('CREATE DATABASE ' . self::DATABASE_NAME);
        try {
            $process = new Process(
                [PHP_BINARY, '-d', 'memory_limit=1G', dirname(__DIR__, 2) . '/app/bin/console', DriveSchemaApply::COMMAND_NAME, '--dryRun', '--no-ansi'],
                null,
                [
                    'PLATFORM_DB_DEFAULT_HOST' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'],
                    'PLATFORM_DB_DEFAULT_PORT' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'],
                    'PLATFORM_DB_DEFAULT_DATABASE' => self::DATABASE_NAME,
                ] + $this->getKernelEnvironment(),
                null,
                300
            );
            $process->run();
            $output = $process->getOutput() . $process->getErrorOutput();
            $this->assertSame(0, $process->getExitCode(), $output);
            $this->assertStringContainsString('CREATE COLLATION', $output);
            $this->assertStringContainsString('CREATE EXTENSION IF NOT EXISTS "unaccent"', $output);
            foreach (['DriveSpaces', 'DriveNodes', 'DriveFileVersions', 'DriveBlobs'] as $tableName) {
                $this->assertStringContainsString('-- ' . $tableName . ': CREATE_TABLE', $output);
            }
            $this->assertStringNotContainsString('-- Crons:', $output, 'an excluded Core table is not proposed');
            $this->assertStringContainsString('CREATE INDEX CONCURRENTLY IF NOT EXISTS drive_messenger_delivered', $output, 'the dry run shows the index');
            $this->assertStringContainsString('Dry run done.', $output);

            $dryRunDatabaseConnection = $this->createDirectConnection(self::DATABASE_NAME);
            $this->assertSame(0, (int)$dryRunDatabaseConnection->fetchOne("SELECT count(*) FROM pg_tables WHERE schemaname = 'public'"));
            $this->assertSame(0, (int)$dryRunDatabaseConnection->fetchOne("SELECT count(*) FROM pg_collation WHERE collname = 'ddd_ci_ai'"));
            $this->assertSame(0, (int)$dryRunDatabaseConnection->fetchOne("SELECT count(*) FROM pg_proc WHERE proname LIKE 'ddd\\_%'"));
            $this->assertSame(0, (int)$dryRunDatabaseConnection->fetchOne("SELECT count(*) FROM pg_extension WHERE extname IN ('pg_trgm', 'unaccent')"));
            $dryRunDatabaseConnection->close();
        } finally {
            $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME . ' WITH (FORCE)');
            $serverConnection->close();
        }
    }

    public function testAnApplyOnADatabaseOfAnUnreleasedBuildDropsItsWithdrawnColumnWithoutAllowDestructive(): void
    {
        $serverConnection = $this->createDirectConnection('postgres');
        $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME);
        $serverConnection->executeStatement('CREATE DATABASE ' . self::DATABASE_NAME);
        try {
            $firstApply = $this->runSchemaApply();
            $this->assertSame(0, $firstApply->getExitCode(), $firstApply->getOutput() . $firstApply->getErrorOutput());
            // a database of a 0.5.0 build before its release: the column `DriveBlobs.isScanSkipped`, which no release maps
            $databaseConnection = $this->createDirectConnection(self::DATABASE_NAME);
            $databaseConnection->executeStatement('ALTER TABLE "DriveBlobs" ADD COLUMN "isScanSkipped" BOOLEAN');

            $secondApply = $this->runSchemaApply();
            $this->assertSame(0, $secondApply->getExitCode(), $secondApply->getOutput() . $secondApply->getErrorOutput());
            $this->assertSame(0, (int)$databaseConnection->fetchOne(
                "SELECT count(*) FROM information_schema.columns WHERE table_name = 'DriveBlobs' AND column_name = 'isScanSkipped'"
            ), 'the withdrawn column is gone, no --allowDestructive needed');
            $thirdApply = $this->runSchemaApply();
            $this->assertSame(0, $thirdApply->getExitCode(), 'idempotent: ' . $thirdApply->getOutput() . $thirdApply->getErrorOutput());
            $databaseConnection->close();
        } finally {
            $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME . ' WITH (FORCE)');
            $serverConnection->close();
        }
    }

    /**
     * The withdrawn column's drop takes the ACCESS EXCLUSIVE lock of `DriveBlobs`: on a released database (no such
     * column) the apply issues no `ALTER TABLE` and passes beside an open transaction on the table; where the column
     * exists, the drop waits at most `WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT` and the job fails instead of queueing every
     * request on the table behind it.
     */
    public function testTheWithdrawnColumnDropTakesNoLockOnAReleasedDatabaseAndWaitsBriefly(): void
    {
        $serverConnection = $this->createDirectConnection('postgres');
        $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME);
        $serverConnection->executeStatement('CREATE DATABASE ' . self::DATABASE_NAME);
        try {
            $firstApply = $this->runSchemaApply();
            $this->assertSame(0, $firstApply->getExitCode(), $firstApply->getOutput() . $firstApply->getErrorOutput());
            $databaseConnection = $this->createDirectConnection(self::DATABASE_NAME);
            $this->assertSame([], DriveSchemaApply::buildWithdrawnColumnDropStatements($databaseConnection), 'a released database: nothing to drop');

            $readerConnection = $this->createDirectConnection(self::DATABASE_NAME);
            $readerConnection->beginTransaction();
            $readerConnection->fetchAllAssociative('SELECT * FROM "DriveBlobs" LIMIT 1');
            try {
                $applyBesideReader = $this->runSchemaApply();
                $this->assertSame(0, $applyBesideReader->getExitCode(), 'no lock of DriveBlobs taken: ' . $applyBesideReader->getOutput() . $applyBesideReader->getErrorOutput());
            } finally {
                $readerConnection->rollBack();
            }

            $databaseConnection->executeStatement('ALTER TABLE "DriveBlobs" ADD COLUMN "isScanSkipped" BOOLEAN');
            $this->assertSame(['ALTER TABLE "DriveBlobs" DROP COLUMN IF EXISTS "isScanSkipped"'], DriveSchemaApply::buildWithdrawnColumnDropStatements($databaseConnection));
            $readerConnection->beginTransaction();
            $readerConnection->fetchAllAssociative('SELECT * FROM "DriveBlobs" LIMIT 1');
            try {
                $applyBlocked = $this->runSchemaApply();
                $output = $applyBlocked->getOutput() . $applyBlocked->getErrorOutput();
                $this->assertSame(1, $applyBlocked->getExitCode(), $output);
                $this->assertStringContainsString('lock timeout', $output);
                // the dry run runs the drop inside its own transaction: it reports the lock timeout itself, not the
                // aborted transaction a later statement would meet
                $dryRunBlocked = $this->runSchemaApply(true);
                $dryRunOutput = $dryRunBlocked->getOutput() . $dryRunBlocked->getErrorOutput();
                $this->assertSame(1, $dryRunBlocked->getExitCode(), $dryRunOutput);
                $this->assertStringContainsString('lock timeout', $dryRunOutput);
                $this->assertStringNotContainsString('current transaction is aborted', $dryRunOutput);
            } finally {
                $readerConnection->rollBack();
                $readerConnection->close();
            }
            $applyAfterReader = $this->runSchemaApply();
            $this->assertSame(0, $applyAfterReader->getExitCode(), $applyAfterReader->getOutput() . $applyAfterReader->getErrorOutput());
            $this->assertSame([], DriveSchemaApply::buildWithdrawnColumnDropStatements($databaseConnection), 'dropped once the reader was gone');
            $databaseConnection->close();
        } finally {
            $serverConnection->executeStatement('DROP DATABASE IF EXISTS ' . self::DATABASE_NAME . ' WITH (FORCE)');
            $serverConnection->close();
        }
    }

    /** `app:drive:schema:apply` (`--dryRun` with `$isDryRun`) on the test's own database, as its own process */
    protected function runSchemaApply(bool $isDryRun = false): Process
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=1G', dirname(__DIR__, 2) . '/app/bin/console', DriveSchemaApply::COMMAND_NAME, ...($isDryRun ? ['--dryRun'] : []), '--no-ansi'],
            null,
            [
                'PLATFORM_DB_DEFAULT_HOST' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'],
                'PLATFORM_DB_DEFAULT_PORT' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'],
                'PLATFORM_DB_DEFAULT_DATABASE' => self::DATABASE_NAME,
            ] + $this->getKernelEnvironment(),
            null,
            300
        );
        $process->run();
        return $process;
    }

    protected function createDirectConnection(string $databaseName): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'],
            'port' => (int)$_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'],
            'dbname' => $databaseName,
            'user' => $_ENV['PLATFORM_DB_DEFAULT_USER'],
            'password' => $_ENV['PLATFORM_DB_DEFAULT_PASSWORD'],
        ]);
    }

    /** @return array<string, string> The test kernel's environment (tests/bootstrap.php), handed to the console process */
    protected function getKernelEnvironment(): array
    {
        $kernelEnvironment = [];
        foreach ($_ENV as $variableName => $value) {
            if (is_string($value)) {
                $kernelEnvironment[$variableName] = $value;
            }
        }
        return $kernelEnvironment;
    }
}

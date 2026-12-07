<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Query\DriveDqlFunctions;
use DDD\Domain\Base\Repo\DB\Dialect\Schema\DdlStatement;
use DDD\Domain\Base\Repo\DB\Dialect\Schema\DdlStatements;
use DDD\Domain\Base\Repo\DB\Dialect\SqlDialect;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Database\Diff\DBTableDiff;
use DDD\Domain\Common\Services\DatabaseSchemaDiffService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The service's schema (operations sheet, "schema"): the pre-rollout job of every release, run with the schema owner
 * role on the direct (non-pooled) host. In order: the PostgreSQL extensions, collation and `ddd_*` functions (Core's
 * statements, idempotent); the diff of the entity-derived schema against the live one (Core's schema diff; the three
 * `DriveExternal*` tables are left out by `Base.Repo.database.excludedTables`), applied when it only adds or changes —
 * a diff that drops a table or a column stops the job unless `--allowDestructive` (columns only unreleased builds
 * created are dropped before the diff: {@see WITHDRAWN_DEVELOPMENT_COLUMNS}); the Messenger table of the jobs.
 * `--dryRun` prints the statements only: it runs the ensure statements and the diff inside one transaction that it
 * rolls back (PostgreSQL DDL is transactional), so on an empty database the diff sees the collation and functions it
 * would get, and nothing stays behind.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Creates or updates the drive service schema: extensions and functions, the entity tables (schema diff), the Messenger table')]
class DriveSchemaApply extends Command
{
    public const string COMMAND_NAME = 'app:drive:schema:apply';

    /** The extensions the drive's schema needs: `unaccent` for `ddd_unaccent` / `ddd_fold` and the text search configurations, `pg_trgm` for Core's NAME-mode search. Both are trusted extensions. */
    public const array REQUIRED_EXTENSIONS = ['pg_trgm', 'unaccent'];

    /**
     * Columns that only unreleased builds created and no release maps, by the Doctrine model of their table: dropped when present before the diff
     * (`DROP COLUMN IF EXISTS`), so a development database of such a build passes the job without `--allowDestructive`.
     * Nothing reads them; a released database never had them. `DriveBlobs.isScanSkipped`: builds of 0.5.0 before its
     * release (the scan of a blob is recorded by `scanLimitBytes`).
     */
    public const array WITHDRAWN_DEVELOPMENT_COLUMNS = [DBDriveBlobModel::class => ['isScanSkipped']];

    protected function configure(): void
    {
        $this
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Print the statements; nothing stays (the ensure statements and the diff run in a transaction that is rolled back)')
            ->addOption('allowDestructive', null, InputOption::VALUE_NONE, 'Also apply a diff that drops tables or columns')
            ->addOption('bypassLargeTableGuard', null, InputOption::VALUE_NONE, 'Apply a change of a large table directly (Core refuses it by default)');
    }

    /**
     * Core's ensure() narrowed to what the drive uses: of the extensions only {@see REQUIRED_EXTENSIONS} (both trusted:
     * the database owner creates them, no superuser), and no statement that needs a type of a left-out extension
     * (`vec_totext(vector)`). The collation `ddd_ci_ai` (ICU), the `ddd_*` functions and the text search
     * configurations stay; the drive adds its collation `drive_natural` (ICU, natural order of names,
     * {@see DriveDqlFunctions::NATURAL_COLLATION}); all of them need only the owner's CREATE on schema `public`.
     */
    public static function buildEnsureStatements(DdlStatements $coreEnsureStatements): DdlStatements
    {
        $keptStatements = [];
        foreach ($coreEnsureStatements->getElements() as $statement) {
            if ($statement->phase === DdlStatement::PHASE_EXTENSION) {
                if (preg_match('/CREATE EXTENSION IF NOT EXISTS "([a-z_]+)"/', $statement->sql, $extensionMatches) !== 1
                    || !in_array($extensionMatches[1], self::REQUIRED_EXTENSIONS, true)
                ) {
                    continue;
                }
            } elseif (preg_match('/\b(vector|geometry|geography)\b/i', $statement->sql) === 1) {
                continue;
            }
            $keptStatements[] = $statement;
        }
        // the natural order of names in file lists (DRIVE_NATURAL): ICU like ddd_ci_ai, additive, idempotent
        $keptStatements[] = new DdlStatement(sql: DriveDqlFunctions::CREATE_NATURAL_COLLATION_SQL, phase: DdlStatement::PHASE_COLLATION);
        return DdlStatements::fromStatements(...$keptStatements)->sortedByPhase();
    }

    /**
     * The drops of {@see WITHDRAWN_DEVELOPMENT_COLUMNS}, each `IF EXISTS` (a no-op on a released database)
     *
     * @return string[]
     */
    public static function buildWithdrawnColumnDropStatements(): array
    {
        $dropStatements = [];
        foreach (static::WITHDRAWN_DEVELOPMENT_COLUMNS as $modelClass => $columnNames) {
            $tableName = $modelClass::getTableName();
            foreach ($columnNames as $columnName) {
                $dropStatements[] = 'ALTER TABLE IF EXISTS "' . $tableName . '" DROP COLUMN IF EXISTS "' . $columnName . '"';
            }
        }
        return $dropStatements;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dryRun');
        $sqlDialect = EntityManagerFactory::getDialect();
        if ($sqlDialect->name() !== SqlDialect::POSTGRES) {
            $symfonyStyle->error('The drive service runs on PostgreSQL only.');
            return Command::FAILURE;
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        if ($isDryRun) {
            // the diff of an empty database needs the collation and functions: create them in a transaction, roll back
            $connection->beginTransaction();
        }
        try {
            $ensureStatements = static::buildEnsureStatements($sqlDialect->ddlRenderer()->ensure());
            if ($isDryRun) {
                foreach ($ensureStatements->getElements() as $statement) {
                    $output->writeln(rtrim($statement->sql, "; \n") . ';');
                    $connection->executeStatement($statement->sql);
                }
            } else {
                $connection->beginTransaction();
                try {
                    foreach ($ensureStatements->getElements() as $statement) {
                        $connection->executeStatement($statement->sql);
                    }
                    $connection->commit();
                } catch (Throwable $throwable) {
                    $connection->rollBack();
                    throw $throwable;
                }
                $symfonyStyle->text(sprintf('%d statements: extensions %s, collation, ddd_* functions.', $ensureStatements->count(), implode(', ', self::REQUIRED_EXTENSIONS)));
            }

            foreach (static::buildWithdrawnColumnDropStatements() as $withdrawnColumnDropSql) {
                if ($isDryRun) {
                    $output->writeln($withdrawnColumnDropSql . ';');
                }
                $connection->executeStatement($withdrawnColumnDropSql);
            }

            /** @var DatabaseSchemaDiffService $databaseSchemaDiffService */
            $databaseSchemaDiffService = DDDService::instance()->getService(DatabaseSchemaDiffService::class);
            $tableDiffs = $databaseSchemaDiffService->computeDiffs();
            $destructiveTables = [];
            $changedTables = 0;
            foreach ($tableDiffs->getElements() as $tableDiff) {
                if ($tableDiff->changeType === DBTableDiff::CHANGE_TYPE_NO_CHANGE) {
                    continue;
                }
                $changedTables++;
                if ($tableDiff->changeType === DBTableDiff::CHANGE_TYPE_DROP_TABLE || $tableDiff->severity !== DBTableDiff::SEVERITY_ADDITIVE) {
                    $destructiveTables[] = $tableDiff->sqlTableName . ' (' . $tableDiff->changeType . ', ' . $tableDiff->severity . ')';
                }
                if ($isDryRun) {
                    $output->writeln('-- ' . $tableDiff->sqlTableName . ': ' . $tableDiff->changeType);
                    $output->writeln(trim($tableDiff->sql));
                }
            }
            if ($destructiveTables !== [] && !$input->getOption('allowDestructive')) {
                $symfonyStyle->error("The diff drops or narrows:\n- " . implode("\n- ", $destructiveTables) . "\nRun with --allowDestructive after a review.");
                return Command::FAILURE;
            }
            if (!$isDryRun && $changedTables > 0) {
                $remainingDiffs = $databaseSchemaDiffService->applyDiffs($tableDiffs, true, (bool)$input->getOption('bypassLargeTableGuard'));
                $remainingCount = 0;
                foreach ($remainingDiffs->getElements() as $remainingDiff) {
                    if ($remainingDiff->changeType !== DBTableDiff::CHANGE_TYPE_NO_CHANGE) {
                        $remainingCount++;
                    }
                }
                if ($remainingCount > 0) {
                    $symfonyStyle->error(sprintf('%d tables still differ after the apply; run --dryRun to see them.', $remainingCount));
                    return Command::FAILURE;
                }
            }
            $symfonyStyle->text(sprintf('%d tables %s.', $changedTables, $isDryRun ? 'would change' : 'changed'));

            $messengerConnection = DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=default');
            if ($isDryRun) {
                $output->writeln('-- the Messenger table ' . DriveDoctrineTransportFactory::TABLE_NAME . ' (created when missing)');
            } else {
                $messengerConnection->setup();
                $symfonyStyle->text('Messenger table ' . DriveDoctrineTransportFactory::TABLE_NAME . ' ready.');
            }
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable::class . ': ' . $throwable->getMessage());
            return Command::FAILURE;
        } finally {
            if ($isDryRun && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        $symfonyStyle->success($isDryRun ? 'Dry run done.' : 'Schema ready.');
        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\Base\Repo\DB\Dialect\Schema\DdlStatement;
use DDD\Domain\Base\Repo\DB\Dialect\Schema\PostgresDdlRenderer;
use DDD\Symfony\Commands\CloudDrive\DriveSchemaApply;
use DDD\Domain\CloudDrive\Repo\DB\Server\Query\DriveDqlFunctions;
use PHPUnit\Framework\TestCase;

/** app:drive:schema:apply creates only what the database owner may create: pg_trgm and unaccent, no vector/postgis */
class DriveSchemaEnsureTest extends TestCase
{
    public function testOnlyTrustedExtensionsAndNoVectorFunction(): void
    {
        $statements = DriveSchemaApply::buildEnsureStatements((new PostgresDdlRenderer())->ensure());
        $extensionSql = [];
        foreach ($statements->getElements() as $statement) {
            if ($statement->phase === DdlStatement::PHASE_EXTENSION) {
                $extensionSql[] = $statement->sql;
            }
            $this->assertDoesNotMatchRegularExpression('/\bvector\b|\bpostgis\b|pg_stat_statements|vectorscale/', $statement->sql);
        }
        $this->assertSame(['CREATE EXTENSION IF NOT EXISTS "pg_trgm"', 'CREATE EXTENSION IF NOT EXISTS "unaccent"'], $extensionSql);
        $this->assertStringContainsString('ddd_ci_ai', implode("\n", $statements->getSqlList()));
        $this->assertContains(DriveDqlFunctions::CREATE_NATURAL_COLLATION_SQL, $statements->getSqlList(), 'the natural order of file lists needs its ICU collation');
    }
}

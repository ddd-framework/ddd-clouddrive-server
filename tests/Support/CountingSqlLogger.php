<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Logging\SQLLogger;

/**
 * Records the SQL statements a connection sends while it is attached ({@see attachTo()}): the query-count tests of
 * the lists read it to show that a page costs a fixed number of statements, not some per item.
 */
class CountingSqlLogger implements SQLLogger
{
    /** @var string[] the statements in the order they were sent */
    public array $statements = [];

    protected ?SQLLogger $previousSqlLogger = null;

    protected ?Connection $connection = null;

    public function attachTo(Connection $connection): static
    {
        $this->connection = $connection;
        $this->previousSqlLogger = $connection->getConfiguration()->getSQLLogger();
        $connection->getConfiguration()->setSQLLogger($this);
        return $this;
    }

    public function detach(): void
    {
        $this->connection?->getConfiguration()->setSQLLogger($this->previousSqlLogger);
        $this->connection = null;
    }

    public function startQuery($sql, ?array $params = null, ?array $types = null): void
    {
        $this->statements[] = (string)$sql;
        $this->previousSqlLogger?->startQuery($sql, $params, $types);
    }

    public function stopQuery(): void
    {
        $this->previousSqlLogger?->stopQuery();
    }

    /** The statements that read rows (SELECT and WITH), the writes and the session settings left out */
    public function countReadStatements(): int
    {
        $readStatementCount = 0;
        foreach ($this->statements as $statement) {
            if (preg_match('/^\s*\(?\s*(SELECT|WITH)\b/i', $statement) === 1) {
                $readStatementCount++;
            }
        }
        return $readStatementCount;
    }
}

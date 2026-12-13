<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL `DRIVE_FOLDED_NAME(expr)` → `(ddd_fold(expr) COLLATE "C")`: the expression of the trigram index on
 * `DriveNode.nameFolded` (Core's NAME fulltext index on PostgreSQL), so a `LIKE '%word%'` on it is answered by the index
 * instead of a scan of the space. Used on both sides of the name search: the column and the pattern
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveNodesService::applyNameSearch()}).
 */
class DriveFoldedName extends FunctionNode
{
    protected mixed $expression;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->expression = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return '(ddd_fold(' . $this->expression->dispatch($sqlWalker) . ') COLLATE "C")';
    }
}

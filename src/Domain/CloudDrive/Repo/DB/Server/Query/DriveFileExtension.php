<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL `DRIVE_EXTENSION(expr)` → the extension of a name in lower case without the dot, '' without one; the same as
 * {@see \DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily::findExtension()} (the text after the last dot, a dot at
 * the start does not count: `.env` has none).
 */
class DriveFileExtension extends FunctionNode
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
        return "COALESCE(LOWER(SUBSTRING(CAST(" . $this->expression->dispatch($sqlWalker) . " AS TEXT) FROM '^.+\\.([^.]*)$')), '')";
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL `DRIVE_NATURAL(expr)` → `(CAST(expr AS TEXT) COLLATE "drive_natural")`: a name in the drive's natural order —
 * case and accents do not matter, digits compare by their number ("Datei 2" before "Datei 10"). The ICU collation
 * {@see DriveDqlFunctions::NATURAL_COLLATION} is created by `app:drive:schema:apply`. Used for ordering and for the
 * keyset cursor of a folder listing; never for equality of names (the unique key of a folder stays `nameSlot`).
 */
class DriveNaturalOrder extends FunctionNode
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
        return '(CAST(' . $this->expression->dispatch($sqlWalker) . ' AS TEXT) COLLATE "' . DriveDqlFunctions::NATURAL_COLLATION . '")';
    }
}

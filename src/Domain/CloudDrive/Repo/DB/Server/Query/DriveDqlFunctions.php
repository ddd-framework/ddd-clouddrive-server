<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Query;

use Doctrine\ORM\Configuration;

/**
 * The DQL functions of the drive's file lists (PostgreSQL only, like the service): `DRIVE_NATURAL` (natural order of
 * names), `DRIVE_EXTENSION` (the extension of a name) and `DRIVE_FOLDED_NAME` (the expression of the trigram name index). Registered on the entity manager's configuration before a
 * list query is built ({@see register()} is idempotent).
 */
class DriveDqlFunctions
{
    /**
     * @var string The ICU collation of the natural order: primary strength (case and accents do not matter), numeric
     * digits (`kn`); deterministic, so names that differ only in case keep a fixed order and `>` on a cursor is exact
     */
    public const string NATURAL_COLLATION = 'drive_natural';

    /** @var string The statement that creates it (part of `app:drive:schema:apply`; needs PostgreSQL with ICU) */
    public const string CREATE_NATURAL_COLLATION_SQL = 'CREATE COLLATION IF NOT EXISTS "' . self::NATURAL_COLLATION
        . '" (provider = icu, locale = \'und-u-ks-level1-kn-true\', deterministic = true)';

    public const string FUNCTION_NATURAL = 'DRIVE_NATURAL';
    public const string FUNCTION_EXTENSION = 'DRIVE_EXTENSION';
    public const string FUNCTION_FOLDED_NAME = 'DRIVE_FOLDED_NAME';

    public static function register(Configuration $configuration): void
    {
        if ($configuration->getCustomStringFunction(self::FUNCTION_NATURAL) === null) {
            $configuration->addCustomStringFunction(self::FUNCTION_NATURAL, DriveNaturalOrder::class);
        }
        if ($configuration->getCustomStringFunction(self::FUNCTION_EXTENSION) === null) {
            $configuration->addCustomStringFunction(self::FUNCTION_EXTENSION, DriveFileExtension::class);
        }
        if ($configuration->getCustomStringFunction(self::FUNCTION_FOLDED_NAME) === null) {
            $configuration->addCustomStringFunction(self::FUNCTION_FOLDED_NAME, DriveFoldedName::class);
        }
    }
}

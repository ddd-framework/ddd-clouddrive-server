<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A 0.9 drive export (format `ddd-clouddrive-0.9-export`, version 1; docs/operations.md › Import of a 0.9 drive): the
 * rows of the 0.9 drive tables of a host's database, read in one snapshot, and the host's anchors of its spaces. The
 * host writes it (its own console command); the service reads it with `app:drive:import-0.9`. It holds the drive's
 * metadata (names, paths, tags): treat the file like a database dump.
 */
class DriveLegacyExportBundle extends ValueObject
{
    public const string FORMAT = 'ddd-clouddrive-0.9-export';

    public const int FORMAT_VERSION = 1;

    /** The default prefix of a principal key made from a 0.9 account id (the client's `account:<id>`) */
    public const string DEFAULT_ACCOUNT_PRINCIPAL_KEY_PREFIX = 'account:';

    public string $format = self::FORMAT;

    public int $formatVersion = self::FORMAT_VERSION;

    /** When the host read the tables (UTC, `Y-m-d H:i:s`) */
    public ?string $exportedAt = null;

    /** The host database the rows come from (`current_database()`), checked with --expectSourceDatabase */
    public ?string $sourceDatabase = null;

    /** A 0.9 account id `n` becomes the principal key `<prefix>n` */
    public string $accountPrincipalKeyPrefix = self::DEFAULT_ACCOUNT_PRINCIPAL_KEY_PREFIX;

    public DriveLegacyExportTables $tables;

    public DriveLegacySpaceAnchors $spaceAnchors;

    /** sha256 of the file as read (not part of the file) */
    public string $sha256 = '';

    public function __construct()
    {
        $this->tables = new DriveLegacyExportTables();
        $this->spaceAnchors = new DriveLegacySpaceAnchors();
    }

    /**
     * @return array<int, array<string, scalar|null>> the rows of a 0.9 table; none when the export lacks it
     */
    public function getRowsOfTable(string $tableName): array
    {
        return $this->tables->findTable($tableName)?->rows ?? [];
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->sha256);
    }
}

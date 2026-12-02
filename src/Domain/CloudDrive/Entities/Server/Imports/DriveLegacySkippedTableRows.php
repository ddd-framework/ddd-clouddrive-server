<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The rows of one 0.9 table the import leaves out: rows of a space the export does not hold (0.9 had no foreign keys,
 * a deleted space could leave them behind) that nothing imported points to (DriveLegacyImportService::findSkippedRows()).
 */
class DriveLegacySkippedTableRows extends ValueObject
{
    /** The 0.9 table */
    public string $tableName = '';

    /** @var int[] The ids left out, ascending */
    public array $rowIds = [];

    /**
     * @param int[] $rowIds
     */
    public static function create(string $tableName, array $rowIds): static
    {
        $driveLegacySkippedTableRows = new static();
        $driveLegacySkippedTableRows->tableName = $tableName;
        sort($rowIds);
        $driveLegacySkippedTableRows->rowIds = array_values($rowIds);
        return $driveLegacySkippedTableRows;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->tableName);
    }
}

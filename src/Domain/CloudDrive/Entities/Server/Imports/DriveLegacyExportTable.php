<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The rows of one 0.9 drive table in an export. A row is the table's row as the database returned it: column name =>
 * scalar or null (timestamps as `Y-m-d H:i:s`).
 */
class DriveLegacyExportTable extends ValueObject
{
    /** The table's name in 0.9, e.g. `DriveNodes` */
    public string $tableName = '';

    /** @var array<int, array<string, scalar|null>> */
    public array $rows = [];

    /**
     * @param array<int, array<string, scalar|null>> $rows
     */
    public static function create(string $tableName, array $rows): static
    {
        $driveLegacyExportTable = new static();
        $driveLegacyExportTable->tableName = $tableName;
        $driveLegacyExportTable->rows = array_values($rows);
        return $driveLegacyExportTable;
    }

    public function countRows(): int
    {
        return count($this->rows);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->tableName);
    }
}

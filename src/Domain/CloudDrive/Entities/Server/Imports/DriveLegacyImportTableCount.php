<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/** The rows of one table: in the export, and in the service's table after the import (or at the verification) */
class DriveLegacyImportTableCount extends ValueObject
{
    /** The service's table */
    public string $tableName = '';

    /** Rows of the export for this table */
    public int $exportedRows = 0;

    /** Rows of the export found in the service's table (by id) */
    public int $importedRows = 0;

    /** All rows of the service's table */
    public int $targetRows = 0;

    /** Rows of the export the import leaves out (a space the export does not hold, nothing points to them) */
    public int $skippedRows = 0;

    public static function create(string $tableName, int $exportedRows, int $importedRows, int $targetRows, int $skippedRows = 0): static
    {
        $driveLegacyImportTableCount = new static();
        $driveLegacyImportTableCount->tableName = $tableName;
        $driveLegacyImportTableCount->exportedRows = $exportedRows;
        $driveLegacyImportTableCount->importedRows = $importedRows;
        $driveLegacyImportTableCount->targetRows = $targetRows;
        $driveLegacyImportTableCount->skippedRows = $skippedRows;
        return $driveLegacyImportTableCount;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->tableName);
    }
}

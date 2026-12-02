<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveLegacyExportTable[] $elements
 * @method DriveLegacyExportTable[] getElements()
 * @method DriveLegacyExportTable|null getByUniqueKey(string $uniqueKey)
 */
class DriveLegacyExportTables extends ObjectSet
{
    public function findTable(string $tableName): ?DriveLegacyExportTable
    {
        return $this->getByUniqueKey(DriveLegacyExportTable::uniqueKeyStatic($tableName));
    }
}

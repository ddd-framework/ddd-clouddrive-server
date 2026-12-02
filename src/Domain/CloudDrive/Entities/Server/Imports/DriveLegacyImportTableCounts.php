<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveLegacyImportTableCount[] $elements
 * @method DriveLegacyImportTableCount[] getElements()
 * @method DriveLegacyImportTableCount|null getByUniqueKey(string $uniqueKey)
 */
class DriveLegacyImportTableCounts extends ObjectSet
{
    public function findCountOfTable(string $tableName): ?DriveLegacyImportTableCount
    {
        return $this->getByUniqueKey(DriveLegacyImportTableCount::uniqueKeyStatic($tableName));
    }
}

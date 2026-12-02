<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The rows the import leaves out, per 0.9 table
 *
 * @property DriveLegacySkippedTableRows[] $elements
 * @method DriveLegacySkippedTableRows[] getElements()
 * @method DriveLegacySkippedTableRows|null getByUniqueKey(string $uniqueKey)
 */
class DriveLegacySkippedRows extends ObjectSet
{
    /** @var array<string, array<int, true>> lookup by table and id, built on first use */
    protected array $skippedIdsByTable = [];

    /** @return int[] */
    public function findRowIdsOfTable(string $tableName): array
    {
        return $this->getByUniqueKey(DriveLegacySkippedTableRows::uniqueKeyStatic($tableName))?->rowIds ?? [];
    }

    public function isSkipped(string $tableName, ?int $rowId): bool
    {
        if ($rowId === null) {
            return false;
        }
        if (!isset($this->skippedIdsByTable[$tableName])) {
            $this->skippedIdsByTable[$tableName] = array_fill_keys($this->findRowIdsOfTable($tableName), true);
        }
        return isset($this->skippedIdsByTable[$tableName][$rowId]);
    }

    public function countRows(): int
    {
        $rowCount = 0;
        foreach ($this->getElements() as $driveLegacySkippedTableRows) {
            $rowCount += count($driveLegacySkippedTableRows->rowIds);
        }
        return $rowCount;
    }
}

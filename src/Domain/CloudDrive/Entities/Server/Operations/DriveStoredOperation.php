<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Operations;

use DDD\Domain\Base\Entities\ValueObject;

/** The stored result of a DONE operation key: what a replay rebuilds its answer from (docs/api.md 4.2) */
class DriveStoredOperation extends ValueObject
{
    public int $responseStatus = 200;

    /** @var string The result kind the answer is rebuilt by (DriveRoute::RESULT_*) */
    public string $resultKind = '';

    /** @var array<string, mixed> ids and per-item results, never entity images */
    public array $resultIds = [];

    /** @param array<string, mixed> $row a row of DriveOperations */
    public static function fromRow(array $row): static
    {
        $driveStoredOperation = new static();
        $driveStoredOperation->responseStatus = (int)($row['responseStatus'] ?? 200);
        $driveStoredOperation->resultKind = (string)($row['resultKind'] ?? '');
        $resultIds = json_decode((string)($row['resultIds'] ?? '{}'), true);
        $driveStoredOperation->resultIds = is_array($resultIds) ? $resultIds : [];
        return $driveStoredOperation;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->resultKind . ':' . json_encode($this->resultIds));
    }
}

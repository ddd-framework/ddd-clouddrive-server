<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One creator of the live nodes of a space or folder (C18), for the uploader filter of a file list: the principal key
 * the filter takes (`uploadedBy`) and how many nodes it created. `name` stays null in the service's answer: the client
 * fills it (docs/api.md 3.1). Pending client change: the client's `DriveUploader`.
 */
class DriveUploader extends ValueObject
{
    /** @var string The principal key (`account:<id>`, `system:<job>`) */
    public string $principalKey = '';

    /** @var string|null The display name; filled by the client */
    public ?string $name = null;

    /** @var int Live files and folders this principal created in the scope */
    public int $nodeCount = 0;

    /** @var int Of them files */
    public int $fileCount = 0;

    public static function create(string $principalKey, int $nodeCount, int $fileCount): static
    {
        $driveUploader = new static();
        $driveUploader->principalKey = $principalKey;
        $driveUploader->nodeCount = $nodeCount;
        $driveUploader->fileCount = $fileCount;
        return $driveUploader;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->principalKey);
    }
}

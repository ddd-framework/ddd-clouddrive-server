<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;

/** K18: one released blob of the space and its path inside the archive (`folder/sub/name.ext`) */
class DriveArchiveBlobEntry extends ValueObject
{
    public int $driveBlobId = 0;

    public string $path = '';

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->driveBlobId . "\t" . $this->path);
    }
}

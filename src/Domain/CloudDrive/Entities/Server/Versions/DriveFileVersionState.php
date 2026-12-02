<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Infrastructure\Base\DateTime\DateTime;

/** D5: a version with the state of its blob (pending client change) */
class DriveFileVersionState extends ValueObject
{
    public DriveFileVersion $driveFileVersion;

    public int $driveNodeId = 0;

    public ?string $blobState = null;

    public ?string $blobStateReasonCode = null;

    public ?DateTime $blobCreatedAt = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)(int)($this->driveFileVersion->id ?? 0));
    }
}

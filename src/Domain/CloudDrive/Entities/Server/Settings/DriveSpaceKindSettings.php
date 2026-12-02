<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/** The defaults of one space kind (docs/api.md L2, 3.1; pending client change), from `CloudDrive.Server.spaceKinds` */
class DriveSpaceKindSettings extends ValueObject
{
    public string $kind = '';

    public ?string $label = null;

    public ?int $quotaBytes = null;

    public ?int $maxFileSizeBytes = null;

    public ?int $keptVersions = null;

    public ?int $versionRetentionDays = null;

    public ?int $trashRetentionDays = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->kind);
    }
}

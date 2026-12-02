<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/** One system folder (docs/api.md L2, 3.1; pending client change): its name and the expiry of its files */
class DriveSystemFolderSettings extends ValueObject
{
    public string $name = '';

    public ?int $expiryDays = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->name);
    }
}

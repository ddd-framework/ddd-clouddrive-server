<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/** One system folder (docs/api.md L2, 3.1, 4.13; pending client change): its name, the expiry of its files and whether they are scanned */
class DriveSystemFolderSettings extends ValueObject
{
    public string $name = '';

    public ?int $expiryDays = null;

    /**
     * @var bool Whether files written below the folder go through the malware scan like everywhere else (`.agent`:
     *     foreign web downloads) or are released unscanned (`work`: the sandbox's scratch). A folder configured without
     *     `scan` is not scanned (the behaviour before 0.5.0), except `.agent` ({@see DEFAULT_SCANNED_FOLDER_NAMES})
     */
    public bool $scan = false;

    /** @var string[] Folders scanned when their configuration names no `scan` */
    public const array DEFAULT_SCANNED_FOLDER_NAMES = ['.agent'];

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->name);
    }
}

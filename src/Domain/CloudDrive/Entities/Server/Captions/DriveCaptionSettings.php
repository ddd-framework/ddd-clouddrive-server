<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Captions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;

/**
 * Machine captions of pictures (`contentIndex.captions`): on by default; a tenant switches them off with
 * `contentIndex.captions.enabled` false (K19 then lists nothing, K20 refuses `CAPTIONS_OFF`). The host decides whether
 * and with which vision model it writes captions; the service only keeps and indexes them.
 */
class DriveCaptionSettings extends ValueObject
{
    public const string SETTING_PREFIX = 'settings.contentIndex.captions.';

    public const int MAX_CANDIDATES = 500;

    public bool $enabled = true;

    /** @var int Candidates of one K19 page at most */
    public int $maxCandidatesPerPage = 200;

    public static function fromConfig(): static
    {
        $driveCaptionSettings = new static();
        $driveCaptionSettings->enabled = (bool)(DriveServerSettings::get(self::SETTING_PREFIX . 'enabled') ?? true);
        $driveCaptionSettings->maxCandidatesPerPage = max(1, min(self::MAX_CANDIDATES, (int)(DriveServerSettings::get(self::SETTING_PREFIX . 'maxCandidatesPerPage') ?? 200)));
        return $driveCaptionSettings;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

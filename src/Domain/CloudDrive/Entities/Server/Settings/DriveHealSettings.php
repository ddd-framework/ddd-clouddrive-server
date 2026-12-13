<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Settings;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;

/**
 * How `app:drive:maintain` heals the content index and the previews after an outage (`CloudDrive.Server.settings.heal`,
 * docs/operations.md › Content index › Self-healing): points without a meaning vector queued at backfill priority,
 * FAILED index tasks, document texts and previews whose cause lay outside the file retried after a pause (at most
 * `maxRetries` times), and a slow sweep over the files for those without index text or without any point. Every
 * amount is bounded per run (one run every {@see MAINTENANCE_INTERVAL_MINUTES} minutes).
 */
class DriveHealSettings extends ValueObject
{
    /** @var int The minutes between two maintenance runs (the `drive-maintain` loop's 900 s): a rate per minute times this is one run's budget */
    public const int MAINTENANCE_INTERVAL_MINUTES = 15;

    public const int DEFAULT_VECTORS_RATE_PER_MINUTE = 20;

    public const int DEFAULT_SWEEP_RATE_PER_MINUTE = 20;

    public const int DEFAULT_TEXT_REQUESTS_PER_RUN = 10;

    public const int DEFAULT_RETRY_PAUSE_HOURS = 6;

    public const int DEFAULT_MAX_RETRIES = 3;

    /** @var int Files whose points lack a meaning vector queued per minute of the maintenance interval (0 = off) */
    public int $vectorsRatePerMinute = self::DEFAULT_VECTORS_RATE_PER_MINUTE;

    /** @var int Files the sweep looks at per minute of the maintenance interval (0 = no sweep) */
    public int $sweepRatePerMinute = self::DEFAULT_SWEEP_RATE_PER_MINUTE;

    /** @var int Text derivations the sweep requests per run at most (`drive_derive` has no priority: a few per run) */
    public int $textRequestsPerRun = self::DEFAULT_TEXT_REQUESTS_PER_RUN;

    /** @var int Hours a FAILED index task, document text or preview waits before the maintenance retries it */
    public int $retryPauseHours = self::DEFAULT_RETRY_PAUSE_HOURS;

    /** @var int Retries by the maintenance at most; past them the failure is final (0 = never retried) */
    public int $maxRetries = self::DEFAULT_MAX_RETRIES;

    public static function fromConfig(): static
    {
        $healConfig = DriveServerSettings::get('settings.heal');
        return static::fromArray(is_array($healConfig) ? $healConfig : []);
    }

    /** @param array<string, mixed> $healConfig the configured values (config shape, method-local) */
    public static function fromArray(array $healConfig): static
    {
        $driveHealSettings = new static();
        $driveHealSettings->vectorsRatePerMinute = max(0, (int)($healConfig['vectorsRatePerMinute'] ?? self::DEFAULT_VECTORS_RATE_PER_MINUTE));
        $driveHealSettings->sweepRatePerMinute = max(0, (int)($healConfig['sweepRatePerMinute'] ?? self::DEFAULT_SWEEP_RATE_PER_MINUTE));
        $driveHealSettings->textRequestsPerRun = max(0, (int)($healConfig['textRequestsPerRun'] ?? self::DEFAULT_TEXT_REQUESTS_PER_RUN));
        $driveHealSettings->retryPauseHours = max(0, (int)($healConfig['retryPauseHours'] ?? self::DEFAULT_RETRY_PAUSE_HOURS));
        $driveHealSettings->maxRetries = max(0, (int)($healConfig['maxRetries'] ?? self::DEFAULT_MAX_RETRIES));
        return $driveHealSettings;
    }

    /** Files one run queues for their missing meaning vectors */
    public function getVectorFilesPerRun(): int
    {
        return $this->vectorsRatePerMinute * self::MAINTENANCE_INTERVAL_MINUTES;
    }

    /** Files one run of the sweep looks at */
    public function getSweepFilesPerRun(): int
    {
        return $this->sweepRatePerMinute * self::MAINTENANCE_INTERVAL_MINUTES;
    }

    public function getRetryPauseMinutes(): int
    {
        return $this->retryPauseHours * 60;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic('driveHealSettings');
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Libs\Config;

/**
 * The settings of the job queue's codec and control (`CloudDrive.Server.settings.queue`; docs/operations.md › Job
 * queue), each with its default when the setting is missing or not a positive number.
 */
class DriveQueueSettings extends ValueObject
{
    public const string SETTINGS_PATH = 'CloudDrive.Server.settings.queue';

    public int $maxRowBytes = 65536;

    public int $maxMessageAgeSeconds = 7 * 86400;

    public int $replayLedgerRetentionSeconds = 8 * 86400;

    public int $fetchDeadlineSeconds = 10;

    public int $ackDeadlineSeconds = 10;

    /** @var int[] Handler deadline in seconds by queue name */
    public array $handleDeadlineSecondsByQueue = [
        'drive_ingest' => 900,
        'drive_ingest_bulk' => 1800,
        'drive_render' => 300,
        'drive_transfer' => 1800,
        'drive_derive' => 300,
        'drive_index' => 900,
    ];

    public int $defaultHandleDeadlineSeconds = 900;

    public int $leaseGraceSeconds = 60;

    public int $heartbeatSeconds = 5;

    public int $heartbeatStaleSeconds = 30;

    public int $maxDeathsPerJob = 3;

    public int $restartBackoffMaxSeconds = 60;

    public int $restartBackoffResetSeconds = 600;

    public static function fromConfig(): static
    {
        $driveQueueSettings = new static();
        $settings = Config::get(self::SETTINGS_PATH);
        if (!is_array($settings)) {
            return $driveQueueSettings;
        }
        foreach (['maxRowBytes', 'maxMessageAgeSeconds', 'replayLedgerRetentionSeconds', 'fetchDeadlineSeconds', 'ackDeadlineSeconds',
            'defaultHandleDeadlineSeconds', 'leaseGraceSeconds', 'heartbeatSeconds', 'heartbeatStaleSeconds', 'maxDeathsPerJob',
            'restartBackoffMaxSeconds', 'restartBackoffResetSeconds'] as $settingName) {
            if (is_numeric($settings[$settingName] ?? null) && (int)$settings[$settingName] > 0) {
                $driveQueueSettings->{$settingName} = (int)$settings[$settingName];
            }
        }
        foreach (is_array($settings['handleDeadlineSeconds'] ?? null) ? $settings['handleDeadlineSeconds'] : [] as $queueName => $seconds) {
            if (is_string($queueName) && is_numeric($seconds) && (int)$seconds > 0) {
                $driveQueueSettings->handleDeadlineSecondsByQueue[$queueName] = (int)$seconds;
            }
        }
        return $driveQueueSettings;
    }

    public function getHandleDeadlineSeconds(string $queueName): int
    {
        return $this->handleDeadlineSecondsByQueue[$queueName] ?? $this->defaultHandleDeadlineSeconds;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic(self::SETTINGS_PATH);
    }
}

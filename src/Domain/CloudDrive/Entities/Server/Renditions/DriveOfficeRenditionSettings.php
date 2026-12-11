<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRenditionSettings as ClientDriveOfficeRenditionSettings;
use DDD\Infrastructure\Libs\Config;

/**
 * {@see ClientDriveOfficeRenditionSettings} read from the service's `CloudDrive.Server.settings.officeRenditions`,
 * with the converter's isolation (`isolation`, `converterRunnerBinary`; docs/operations.md › Converter isolation).
 */
class DriveOfficeRenditionSettings extends ClientDriveOfficeRenditionSettings
{
    /** The converter runs as the converter uid when the runner can switch to it, else as the worker's uid (a warning) */
    public const string ISOLATION_AUTO = 'auto';

    /** The converter runs as the converter uid; a conversion fails (UNAVAILABLE) when the runner cannot switch */
    public const string ISOLATION_CONVERTER_UID = 'converterUid';

    /** The converter runs as the worker's uid, inside the runner when there is one (never switches) */
    public const string ISOLATION_SAME_UID = 'sameUid';

    public const array ISOLATIONS = [self::ISOLATION_AUTO, self::ISOLATION_CONVERTER_UID, self::ISOLATION_SAME_UID];

    /** Where the image installs the runner (docker/converter-runner) */
    public const string DEFAULT_CONVERTER_RUNNER_BINARY = '/usr/local/libexec/clouddrive/clouddrive-converter-run';

    /** @var string How the converter is isolated from the worker: one of {@see ISOLATIONS} */
    public string $isolation = self::ISOLATION_AUTO;

    /** @var string|null The runner's absolute path; null = no runner (the converter is started directly) */
    public ?string $converterRunnerBinary = self::DEFAULT_CONVERTER_RUNNER_BINARY;

    public static function fromConfig(): static
    {
        $renditionsConfig = Config::get('CloudDrive.Server.settings.officeRenditions');
        return static::fromArray(is_array($renditionsConfig) ? $renditionsConfig : []);
    }

    /**
     * @param array<string, mixed> $renditionsConfig the `officeRenditions` block (internal configuration array)
     */
    public static function fromArray(array $renditionsConfig): static
    {
        $driveOfficeRenditionSettings = parent::fromArray($renditionsConfig);
        $isolation = trim((string)($renditionsConfig['isolation'] ?? ''));
        // an unknown value is kept: the conversion refuses it instead of guessing a weaker isolation
        $driveOfficeRenditionSettings->isolation = $isolation !== '' ? $isolation : self::ISOLATION_AUTO;
        if (array_key_exists('converterRunnerBinary', $renditionsConfig)) {
            $converterRunnerBinary = trim((string)$renditionsConfig['converterRunnerBinary']);
            $driveOfficeRenditionSettings->converterRunnerBinary = $converterRunnerBinary !== '' ? $converterRunnerBinary : null;
        }
        return $driveOfficeRenditionSettings;
    }
}

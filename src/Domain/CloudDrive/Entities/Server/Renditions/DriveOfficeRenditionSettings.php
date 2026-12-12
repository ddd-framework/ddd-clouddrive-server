<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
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

    /** @var int The largest file the converter may write (RLIMIT_FSIZE through the runner; `maxFileBytes`) */
    public int $maxFileBytes = 512 * 1024 * 1024;

    /** @var int Descriptors the converter may hold open (RLIMIT_NOFILE through the runner; `maxOpenFiles`) */
    public int $maxOpenFiles = 1024;

    /** @var int Processes of the converter's uid (RLIMIT_NPROC through the runner; `maxProcesses`) */
    public int $maxProcesses = 256;

    public static function fromConfig(): static
    {
        $renditionsConfig = DriveServerSettings::get('settings.officeRenditions');
        $driveOfficeRenditionSettings = static::fromArray(is_array($renditionsConfig) ? $renditionsConfig : []);
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            // multi-tenant: converters of tenant bytes run only in a per-job sandbox (plan §3.3.15), which this release
            // does not wire yet: renditions are off whatever the configuration says
            $driveOfficeRenditionSettings->enabled = false;
        }
        return $driveOfficeRenditionSettings;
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
        foreach (['maxFileBytes', 'maxOpenFiles', 'maxProcesses'] as $limitName) {
            if (is_numeric($renditionsConfig[$limitName] ?? null) && (int)$renditionsConfig[$limitName] > 0) {
                $driveOfficeRenditionSettings->{$limitName} = (int)$renditionsConfig[$limitName];
            }
        }
        return $driveOfficeRenditionSettings;
    }

    /**
     * The runner's limit options (`--max-file-bytes`, `--max-open-files`, `--max-processes`)
     *
     * @return string[]
     */
    public function buildRunnerLimitArguments(): array
    {
        return ['--max-file-bytes', (string)$this->maxFileBytes, '--max-open-files', (string)$this->maxOpenFiles, '--max-processes', (string)$this->maxProcesses];
    }
}

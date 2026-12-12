<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What one converter job needs inside its sandbox (isolation `sandbox`, docs/operations.md › Converter isolation): the
 * job's working directory is bound read-only, so every write of the converter lands in the sandbox's tmpfs of
 * `scratchBytes`, and its result leaves the sandbox on standard output only (at most `maxOutputBytes`):
 * - `profileSourceDirectory`: a directory of the job that is copied to `/tmp/profile` before the converter starts (the
 *   LibreOffice profile the server wrote); null = none;
 * - `outputFilePath`: a file the converter writes inside the sandbox (below `/tmp`), printed to standard output after it
 *   ended successfully; null = the converter's own standard output is the result (a text merge).
 */
class DriveConverterSandboxRequest extends ValueObject
{
    /** Where the profile is copied to inside the sandbox */
    public const string SANDBOX_PROFILE_DIRECTORY = '/tmp/profile';

    /** Where the converter writes its output inside the sandbox */
    public const string SANDBOX_OUTPUT_DIRECTORY = '/tmp/out';

    /** @var int The size of the sandbox's tmpfs in bytes */
    public int $scratchBytes = DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SCRATCH_BYTES;

    /** @var int The largest result the job may print; more stops the converter */
    public int $maxOutputBytes = 0;

    /** @var string|null A directory of the job copied to {@see SANDBOX_PROFILE_DIRECTORY} */
    public ?string $profileSourceDirectory = null;

    /** @var string|null The file inside the sandbox whose content is the result */
    public ?string $outputFilePath = null;

    public static function create(int $scratchBytes, int $maxOutputBytes, ?string $profileSourceDirectory = null, ?string $outputFilePath = null): static
    {
        $driveConverterSandboxRequest = new static();
        $driveConverterSandboxRequest->scratchBytes = $scratchBytes;
        $driveConverterSandboxRequest->maxOutputBytes = $maxOutputBytes;
        $driveConverterSandboxRequest->profileSourceDirectory = $profileSourceDirectory;
        $driveConverterSandboxRequest->outputFilePath = $outputFilePath;
        return $driveConverterSandboxRequest;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}

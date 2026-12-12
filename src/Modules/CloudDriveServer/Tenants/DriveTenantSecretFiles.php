<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The secret files of one directory, read from ONE resolved version: a Kubernetes secret volume swaps its `..data`
 * symlink atomically, so the directory's `..data` is resolved once and every file is read below that target. A file is
 * read up to {@see MAX_FILE_BYTES}; the directory name is derived from a validated tenant id or the platform's own
 * setting, never from a request.
 */
#[Exclude]
class DriveTenantSecretFiles
{
    public const int MAX_FILE_BYTES = 16384;

    /** The files of a tenant's directory; the optional ones may be missing */
    public const array TENANT_FILE_NAMES = [
        'tenant-id',
        'db/host', 'db/port', 'db/database', 'db/user', 'db/password', 'db/directHost', 'db/directPort',
        'storage/url', 'storage/region', 'storage/bucket', 'storage/accessKeyId', 'storage/secretAccessKey', 'storage/pathStyle',
        'storage/prefix',
        'queue/signingKey',
    ];

    public const array OPTIONAL_TENANT_FILE_NAMES = ['storage/pathStyle', 'storage/region', 'storage/prefix'];

    /**
     * @param array<string, string> $contentsByName file contents by name (flat strings; held in memory only)
     */
    public function __construct(
        public readonly string $resolvedDirectory,
        protected array $contentsByName,
    ) {
    }

    /**
     * Reads the named files of a directory through one resolved target. A missing directory reads as no files.
     *
     * @param string[] $fileNames
     */
    public static function readDirectory(string $directory, array $fileNames): static
    {
        $dataLink = $directory . '/..data';
        $resolvedDirectory = is_link($dataLink) ? realpath($dataLink) : realpath($directory);
        $contentsByName = [];
        if ($resolvedDirectory !== false && is_dir($resolvedDirectory)) {
            foreach ($fileNames as $fileName) {
                $filePath = $resolvedDirectory . '/' . $fileName;
                if (!is_file($filePath)) {
                    continue;
                }
                $content = @file_get_contents($filePath, false, null, 0, self::MAX_FILE_BYTES + 1);
                if (is_string($content) && strlen($content) <= self::MAX_FILE_BYTES) {
                    $contentsByName[$fileName] = $content;
                }
            }
        }
        return new static($resolvedDirectory === false ? $directory : $resolvedDirectory, $contentsByName);
    }

    /** The value of a file without the trailing newline a secret tool may add; null when missing */
    public function findValue(string $fileName): ?string
    {
        return isset($this->contentsByName[$fileName]) ? rtrim($this->contentsByName[$fileName], "\r\n") : null;
    }

    public function hasFile(string $fileName): bool
    {
        return isset($this->contentsByName[$fileName]);
    }

    /** @return array<string, string> sha256 per file name, sorted by name */
    public function buildDigests(): array
    {
        $digestsByName = [];
        foreach ($this->contentsByName as $fileName => $content) {
            $digestsByName[$fileName] = hash('sha256', $content);
        }
        ksort($digestsByName);
        return $digestsByName;
    }

    /**
     * The same files again, refused unless their digests equal the generation's (I18: a resource of generation `tg`
     * is built only from the bytes `tg` was computed from).
     *
     * @param array<string, string> $expectedDigests
     * @throws DriveTenantUnavailableException
     */
    public static function readVerified(string $directory, array $expectedDigests): static
    {
        $driveTenantSecretFiles = static::readDirectory($directory, self::TENANT_FILE_NAMES);
        if (!hash_equals(json_encode($expectedDigests), json_encode($driveTenantSecretFiles->buildDigests()))) {
            throw DriveTenantUnavailableException::forCaller();
        }
        return $driveTenantSecretFiles;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The paths taken inside one archive. Two paths collide ignoring case (`Report.pdf` and `report.pdf` collide on Windows
 * and macOS); a colliding path gets ` (2)`, ` (3)` … before the extension of its last segment. Plumbing of one archive,
 * built with `new`, never serialised or persisted.
 */
#[Exclude]
class DriveArchivePaths
{
    /** @var array<string, true> The keys ({@see buildPathKey()}) of the paths taken */
    protected array $usedPathKeys = [];

    /** `$path` itself, or the first free numbered form of it; the result counts as taken from now on */
    public function claimUniquePath(string $path): string
    {
        $candidate = $path;
        $slashPosition = strrpos($path, '/');
        $directory = $slashPosition !== false ? substr($path, 0, $slashPosition + 1) : '';
        $name = $slashPosition !== false ? substr($path, $slashPosition + 1) : $path;
        $dotPosition = mb_strrpos($name, '.');
        $stem = $dotPosition !== false && $dotPosition > 0 ? mb_substr($name, 0, $dotPosition) : $name;
        $extension = $dotPosition !== false && $dotPosition > 0 ? mb_substr($name, $dotPosition) : '';
        for ($number = 2; $this->isPathTaken($candidate); $number++) {
            $candidate = $directory . $stem . ' (' . $number . ')' . $extension;
        }
        $this->markPathTaken($candidate);
        return $candidate;
    }

    /** Counts a path as taken (an entry that is in the archive already) */
    public function markPathTaken(string $path): void
    {
        $this->usedPathKeys[static::buildPathKey($path)] = true;
    }

    public function isPathTaken(string $path): bool
    {
        return isset($this->usedPathKeys[static::buildPathKey($path)]);
    }

    /** The key two paths collide by: lower case */
    public static function buildPathKey(string $path): string
    {
        return mb_strtolower($path);
    }
}

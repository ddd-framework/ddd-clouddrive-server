<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A tenant's key prefix inside its bucket (`storage/prefix` of its secret directory, optional): every object of the
 * tenant lives below it, every listing and sweep stays below it. Strict form: segments of letters, digits, `.`, `_`
 * and `-` (a segment starts with a letter or digit, so no `.` or `..`), separated by single slashes, no leading slash;
 * the trailing slash is added when missing. Anything else is refused (the entry is not served). An empty or missing
 * file means no prefix: the objects lie at the bucket's root, as before.
 */
#[Exclude]
class DriveTenantStoragePrefix
{
    /** The secret file of the prefix */
    public const string SECRET_FILE_NAME = 'storage/prefix';

    /** The longest prefix, trailing slash included (S3 keys are at most 1024 bytes; the drive's own keys follow it) */
    public const int MAX_BYTES = 256;

    /** At most this many segments */
    public const int MAX_SEGMENTS = 8;

    /** One segment */
    public const string SEGMENT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/';

    /** Why the value is no valid prefix; null when it is one (or empty: no prefix) */
    public static function findProblem(string $value): ?string
    {
        $trimmedValue = trim($value);
        if ($trimmedValue === '') {
            return null;
        }
        if (str_starts_with($trimmedValue, '/')) {
            return 'storage/prefix starts with a slash';
        }
        $normalizedValue = str_ends_with($trimmedValue, '/') ? $trimmedValue : $trimmedValue . '/';
        if (strlen($normalizedValue) > self::MAX_BYTES) {
            return sprintf('storage/prefix is longer than %d bytes', self::MAX_BYTES);
        }
        $segments = explode('/', substr($normalizedValue, 0, -1));
        if (count($segments) > self::MAX_SEGMENTS) {
            return sprintf('storage/prefix has more than %d segments', self::MAX_SEGMENTS);
        }
        foreach ($segments as $segment) {
            if ($segment === '') {
                return 'storage/prefix has an empty segment';
            }
            if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                return 'storage/prefix has a segment that is not letters, digits, ".", "_" or "-" starting with a letter or digit';
            }
        }
        return null;
    }

    /**
     * The prefix in its stored form: `a/b/` (one trailing slash), or '' for none. Only for a value without a problem
     * ({@see findProblem()}).
     */
    public static function normalize(string $value): string
    {
        $trimmedValue = trim($value);
        if ($trimmedValue === '') {
            return '';
        }
        return str_ends_with($trimmedValue, '/') ? $trimmedValue : $trimmedValue . '/';
    }
}

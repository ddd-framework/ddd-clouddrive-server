<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The settings a tenant entry may override (`settings` of the entry; docs/operations.md › Tenants › Settings). A path
 * is relative to `CloudDrive.Server.settings`, except `spaceKinds` and `typePolicies` (the files of the same name). A
 * value is data: checked against its type, never evaluated (I12). Everything else — scanner, store, queue, tokens,
 * converter binaries, database — is platform-only: an entry that names it is skipped (`SETTING_NOT_ALLOWED`).
 * Numeric limits are capped at the platform's value when read (`DriveServerSettingsService`).
 */
#[Exclude]
class DriveTenantSettingsAllowlist
{
    public const string TYPE_DATA = 'data';

    public const string TYPE_SPACE_KINDS = 'spaceKinds';

    public const string TYPE_TYPE_POLICIES = 'typePolicies';

    /** The keys of a space kind (config/app/CloudDrive/Server/spaceKinds.php) and their types */
    public const array SPACE_KIND_KEYS = [
        'quotaBytes' => self::TYPE_NON_NEGATIVE_INT,
        'maxFileSizeBytes' => self::TYPE_NON_NEGATIVE_INT,
        'keptVersions' => self::TYPE_NON_NEGATIVE_INT,
        'versionRetentionDays' => self::TYPE_NON_NEGATIVE_INT,
        'trashRetentionDays' => self::TYPE_NON_NEGATIVE_INT,
        'label' => self::TYPE_STRING,
    ];

    /** The keys of a type policy block (config/app/CloudDrive/Server/typePolicies.php) and their types */
    public const array TYPE_POLICY_KEYS = [
        'allowedFamilies' => self::TYPE_STRING_LIST,
        'allowedExtensions' => self::TYPE_STRING_LIST,
        'allowedContentTypes' => self::TYPE_STRING_LIST,
        'maxFileSizeBytes' => self::TYPE_NON_NEGATIVE_INT,
        'refusesContentMismatch' => self::TYPE_BOOL,
    ];

    public const string KIND_NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/';
    public const string TYPE_STRING = 'string';
    public const string TYPE_BOOL = 'bool';
    public const string TYPE_NON_NEGATIVE_INT = 'nonNegativeInt';
    public const string TYPE_POSITIVE_INT = 'positiveInt';
    public const string TYPE_STRING_LIST = 'stringList';
    public const string TYPE_SYSTEM_FOLDERS = 'systemFolders';

    /** Overridable paths and their types */
    public const array ALLOWED_SETTINGS = [
        'spaceKinds' => self::TYPE_SPACE_KINDS,
        'typePolicies' => self::TYPE_TYPE_POLICIES,
        'adminLinkTemplate' => self::TYPE_STRING,
        'accessEventRetentionDays' => self::TYPE_NON_NEGATIVE_INT,
        'accessEventDedupSeconds' => self::TYPE_NON_NEGATIVE_INT,
        'systemFolders' => self::TYPE_SYSTEM_FOLDERS,
        'workingCopyExcludedNames' => self::TYPE_STRING_LIST,
        'unfinishedUploadExpiryHours' => self::TYPE_POSITIVE_INT,
        'officeRenditions.enabled' => self::TYPE_BOOL,
        'derivatives.office.enabled' => self::TYPE_BOOL,
        'archives.maxFiles' => self::TYPE_POSITIVE_INT,
        'archives.maxTotalBytes' => self::TYPE_POSITIVE_INT,
        'archives.maxSelection' => self::TYPE_POSITIVE_INT,
        'archives.lifetimeSeconds' => self::TYPE_POSITIVE_INT,
        'maxBytesRead' => self::TYPE_POSITIVE_INT,
        'asyncTransfer' => self::TYPE_BOOL,
        'contentIndex.enabled' => self::TYPE_BOOL,
        'search.queryLanguages' => self::TYPE_STRING_LIST,
        'search.spelling.enabled' => self::TYPE_BOOL,
        'contentIndex.depthRules' => self::TYPE_DATA,
        'contentIndex.defaultDepth' => self::TYPE_STRING,
        'contentIndex.ocr.enabled' => self::TYPE_BOOL,
        'contentIndex.ocr.languages' => self::TYPE_STRING_LIST,
        'contentIndex.ocr.maxPages' => self::TYPE_NON_NEGATIVE_INT,
        'contentIndex.captions.enabled' => self::TYPE_BOOL,
    ];

    /** Paths whose override is capped at the platform's value (a tenant can only lower them) */
    public const array CAPPED_SETTINGS = [
        'archives.maxFiles',
        'archives.maxTotalBytes',
        'archives.maxSelection',
        'archives.lifetimeSeconds',
        'maxBytesRead',
        'contentIndex.ocr.maxPages',
    ];

    /** Paths whose override can only switch a platform feature off (true only where the platform has it on) */
    public const array SWITCH_OFF_ONLY_SETTINGS = ['officeRenditions.enabled', 'derivatives.office.enabled'];

    /**
     * Why the `settings` block of an entry is refused; null when every leaf is allowlisted and of its type.
     *
     * @param array<string, mixed> $settings the entry's `settings`, nested as in the settings file
     */
    public static function findRefusalReason(array $settings): ?string
    {
        foreach (static::flattenToAllowlistedPaths($settings, '') as $path => $value) {
            $type = self::ALLOWED_SETTINGS[$path] ?? null;
            if ($type === null) {
                return sprintf('the setting "%s" is platform-only', $path);
            }
            if (!static::isValueOfType($value, $type)) {
                return sprintf('the setting "%s" is no %s', $path, $type);
            }
        }
        return null;
    }

    /**
     * The leaves of a settings block by allowlisted path: a path of the allowlist ends the descent (its value is
     * checked whole), any other path descends until an array ends.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function flattenToAllowlistedPaths(array $settings, string $prefix): array
    {
        $valuesByPath = [];
        foreach ($settings as $key => $value) {
            $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
            if (isset(self::ALLOWED_SETTINGS[$path]) || !is_array($value) || array_is_list($value)) {
                $valuesByPath[$path] = $value;
                continue;
            }
            $valuesByPath += static::flattenToAllowlistedPaths($value, $path);
        }
        return $valuesByPath;
    }

    public static function isValueOfType(mixed $value, string $type): bool
    {
        return match ($type) {
            self::TYPE_DATA => is_array($value) && static::isPlainData($value),
            self::TYPE_STRING => is_string($value) && strlen($value) <= 2048,
            self::TYPE_BOOL => is_bool($value),
            self::TYPE_NON_NEGATIVE_INT => is_int($value) && $value >= 0,
            self::TYPE_POSITIVE_INT => is_int($value) && $value >= 1,
            self::TYPE_STRING_LIST => is_array($value) && array_is_list($value) && count($value) <= 200
                && array_filter($value, static fn (mixed $item): bool => !is_string($item) || strlen($item) > 255) === [],
            self::TYPE_SYSTEM_FOLDERS => is_array($value) && static::isSystemFoldersOverride($value),
            self::TYPE_SPACE_KINDS => is_array($value) && static::isKindMap($value, self::SPACE_KIND_KEYS, false),
            self::TYPE_TYPE_POLICIES => is_array($value) && static::isKindMap($value, self::TYPE_POLICY_KEYS, true),
            default => false,
        };
    }

    /**
     * A map of kind names to blocks whose keys are known and typed; a type policy block may carry a `shared` block of
     * the same keys
     *
     * @param array<string, string> $keyTypes
     */
    public static function isKindMap(array $value, array $keyTypes, bool $allowsSharedBlock): bool
    {
        if (count($value) > 100) {
            return false;
        }
        foreach ($value as $kindName => $block) {
            if (!is_string($kindName) || preg_match(self::KIND_NAME_PATTERN, $kindName) !== 1 || !is_array($block) || !static::isTypedBlock($block, $keyTypes, $allowsSharedBlock)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, string> $keyTypes */
    public static function isTypedBlock(array $block, array $keyTypes, bool $allowsSharedBlock): bool
    {
        foreach ($block as $key => $blockValue) {
            if ($allowsSharedBlock && $key === 'shared') {
                if (!is_array($blockValue) || !static::isTypedBlock($blockValue, $keyTypes, false)) {
                    return false;
                }
                continue;
            }
            if (!is_string($key) || !isset($keyTypes[$key]) || !static::isValueOfType($blockValue, $keyTypes[$key])) {
                return false;
            }
        }
        return true;
    }

    /** Scalars, null and nested arrays only (a decoded JSON or YAML value without objects) */
    public static function isPlainData(array $value, int $depth = 0): bool
    {
        if ($depth > 8) {
            return false;
        }
        foreach ($value as $item) {
            if (is_array($item)) {
                if (!static::isPlainData($item, $depth + 1)) {
                    return false;
                }
            } elseif (!is_scalar($item) && $item !== null) {
                return false;
            }
        }
        return true;
    }

    /** `systemFolders.<name>.expiryDays` only (an int ≥ 0 or null); a folder's `scan` stays the platform's */
    public static function isSystemFoldersOverride(array $value): bool
    {
        foreach ($value as $folderName => $folderSettings) {
            if (!is_string($folderName) || !is_array($folderSettings) || array_keys($folderSettings) !== ['expiryDays']) {
                return false;
            }
            $expiryDays = $folderSettings['expiryDays'];
            if (!($expiryDays === null || (is_int($expiryDays) && $expiryDays >= 0))) {
                return false;
            }
        }
        return true;
    }
}

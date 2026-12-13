<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Libs\Config;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The one reader of the drive's settings (`CloudDrive.Server.settings`, `.spaceKinds`, `.typePolicies`): the platform's
 * value, and in multi-tenant mode with a tenant active the tenant's allowlisted overrides on top
 * ({@see DriveTenantSettingsAllowlist}; docs/operations.md › Tenants › Settings):
 *
 * - a capped setting (`archives.*`, `maxBytesRead`) never exceeds the platform's value;
 * - `officeRenditions.enabled` and `derivatives.office.enabled` can only switch renditions (Office previews at upload) off;
 * - `systemFolders.<name>.expiryDays` replaces the folder's expiry only, its scan setting stays the platform's;
 * - `spaceKinds` and `typePolicies` replace the platform's lists whole (a tenant defines its own kinds);
 * - every other path is the platform's, whatever the entry says (the loader skips an entry that names one).
 *
 * `tests/Unit/Tenants/DriveServerSettingsTest.php` fails on a `Config::get('CloudDrive.Server…')` outside this class.
 */
#[Exclude]
class DriveServerSettings
{
    public const string CONFIG_ROOT = 'CloudDrive.Server';

    public const string SETTINGS_ROOT = 'settings';

    /** The roots replaced whole by a tenant's override (their path in the allowlist is the root itself) */
    public const array WHOLE_ROOTS = ['spaceKinds', 'typePolicies'];

    /**
     * A setting by its path below `CloudDrive.Server` (`settings.transfer.contentPathPrefix`, `spaceKinds`).
     */
    public static function get(string $path): mixed
    {
        $rootName = explode('.', $path, 2)[0];
        $rootValue = Config::get(self::CONFIG_ROOT . '.' . $rootName);
        $driveTenant = static::findActiveTenant();
        if ($driveTenant !== null) {
            $rootValue = static::applyTenantOverrides($rootName, $rootValue, $driveTenant);
        }
        return static::findNestedValue($rootValue, str_contains($path, '.') ? explode('.', $path, 2)[1] : '');
    }

    /** The settings tree of a root with a tenant's allowlisted overrides applied */
    public static function applyTenantOverrides(string $rootName, mixed $rootValue, DriveTenant $driveTenant): mixed
    {
        $overridesByPath = DriveTenantSettingsAllowlist::flattenToAllowlistedPaths($driveTenant->getSettingsOverlay(), '');
        foreach ($overridesByPath as $allowlistedPath => $overrideValue) {
            if (!isset(DriveTenantSettingsAllowlist::ALLOWED_SETTINGS[$allowlistedPath])) {
                continue;
            }
            if (in_array($allowlistedPath, self::WHOLE_ROOTS, true)) {
                if ($allowlistedPath === $rootName) {
                    $rootValue = $overrideValue;
                }
                continue;
            }
            if ($rootName !== self::SETTINGS_ROOT) {
                continue;
            }
            $platformValue = static::findNestedValue($rootValue, $allowlistedPath);
            $effectiveValue = static::buildEffectiveValue($allowlistedPath, $platformValue, $overrideValue);
            $rootValue = static::withNestedValue(is_array($rootValue) ? $rootValue : [], explode('.', $allowlistedPath), $effectiveValue);
        }
        return $rootValue;
    }

    /** The tenant's value of one allowlisted path against the platform's: capped, switched off only, merged */
    public static function buildEffectiveValue(string $allowlistedPath, mixed $platformValue, mixed $overrideValue): mixed
    {
        if (in_array($allowlistedPath, DriveTenantSettingsAllowlist::CAPPED_SETTINGS, true)) {
            // a cap needs the platform's value: without it the tenant's value is not taken (never uncapped)
            return is_numeric($platformValue) && is_int($overrideValue) ? min((int)$platformValue, $overrideValue) : $platformValue;
        }
        if (in_array($allowlistedPath, DriveTenantSettingsAllowlist::SWITCH_OFF_ONLY_SETTINGS, true)) {
            return (bool)$platformValue && $overrideValue === true;
        }
        if ($allowlistedPath === 'systemFolders' && is_array($platformValue) && is_array($overrideValue)) {
            foreach ($overrideValue as $folderName => $folderOverride) {
                if (isset($platformValue[$folderName]) && is_array($platformValue[$folderName])) {
                    // the expiry only; a folder the platform does not have is not created
                    $platformValue[$folderName]['expiryDays'] = $folderOverride['expiryDays'];
                }
            }
            return $platformValue;
        }
        return $overrideValue;
    }

    protected static function findActiveTenant(): ?DriveTenant
    {
        if (!DriveTenantRegistryLoader::isMultiTenantMode()) {
            return null;
        }
        // outside a tenant (a platform command, the transport) the platform's values
        return DriveTenantContextService::instance()->getActiveTenant();
    }

    protected static function findNestedValue(mixed $value, string $path): mixed
    {
        if ($path === '') {
            return $value;
        }
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $tree
     * @param string[] $segments
     * @return array<string, mixed>
     */
    protected static function withNestedValue(array $tree, array $segments, mixed $value): array
    {
        $segment = array_shift($segments);
        $tree[$segment] = $segments === [] ? $value : static::withNestedValue(is_array($tree[$segment] ?? null) ? $tree[$segment] : [], $segments, $value);
        return $tree;
    }
}

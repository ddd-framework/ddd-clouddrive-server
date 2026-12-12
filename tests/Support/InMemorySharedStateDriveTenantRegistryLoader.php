<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistrySharedState;

/** The loader with the web pool's shared state (APCu in production) in memory: a test drops the statics per "request" */
class InMemorySharedStateDriveTenantRegistryLoader extends DriveTenantRegistryLoader
{
    /** @var DriveTenantRegistrySharedState[] by key */
    public static array $sharedStatesByKey = [];

    /** Drops what one request held (its statics), keeps the pool's shared state */
    public static function endRequest(): void
    {
        static::$currentRegistry = null;
        static::$currentSourceDigest = null;
        static::$currentCheckedAt = 0;
    }

    protected static function restoreSharedState(string $tenantsFilePath): void
    {
        $sharedState = static::$sharedStatesByKey[static::buildSharedStateKey($tenantsFilePath)] ?? null;
        if ($sharedState instanceof DriveTenantRegistrySharedState) {
            static::$currentRegistry = $sharedState->registry;
            static::$currentSourceDigest = $sharedState->sourceDigest;
            static::$currentCheckedAt = $sharedState->checkedAt;
        }
    }

    protected static function storeSharedState(string $tenantsFilePath): void
    {
        if (static::$currentRegistry !== null && static::$currentSourceDigest !== null) {
            static::$sharedStatesByKey[static::buildSharedStateKey($tenantsFilePath)] = new DriveTenantRegistrySharedState(static::$currentRegistry, static::$currentSourceDigest, static::$currentCheckedAt);
        }
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;

/**
 * The tenant context of a freshly started consumer (no identity verified yet) facing a tenant database that completed
 * the handshake and then answers nothing: the identity question of `$silentTenantId` sleeps far past every timeout
 */
class SilentDatabaseDriveTenantContextService extends DriveTenantContextService
{
    public string $silentTenantId = 'tenant-a';

    protected function buildDatabaseIdentityQuery(): string
    {
        if ($this->getActiveTenant()?->id !== $this->silentTenantId) {
            return parent::buildDatabaseIdentityQuery();
        }
        return 'SELECT (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) AS system_identifier, oid::bigint AS database_oid
                FROM pg_catalog.pg_database, pg_catalog.pg_sleep(60) WHERE datname = pg_catalog.current_database()';
    }
}

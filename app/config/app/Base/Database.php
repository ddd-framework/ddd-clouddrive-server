<?php

declare(strict_types=1);

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;

/**
 * The database of the service: PostgreSQL only, no table prefix (`Base.Database`, read per key with
 * `Config::getSetting()`). Where the server runs and its credentials are environment variables:
 * PLATFORM_DB_DEFAULT_{HOST,PORT,DATABASE,USER,PASSWORD,SERVER_VERSION,DIRECT_HOST,DIRECT_PORT} (docs/operations.md).
 *
 * `requireActiveScope` follows the mode: on with a tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`), off without one, so
 * a multi-tenant deployment needs no file of its own (docs/operations.md › Tenants › Start checks). A deployment that
 * mounts its own copy of this file keeps the key or sets it true: without it the start checks refuse every tenant.
 */
return [
    'tablePrefix' => '',
    'requireActiveScope' => DriveTenantRegistryLoader::isMultiTenantMode(),
    'scopes' => [
        'DEFAULT' => [
            'driver' => 'pdo_pgsql',
            'doctrineProxyGenerationMode' => 'AUTOGENERATE_FILE_NOT_EXISTS',
            // Core's PdoPgSqlDriver: a connect (handshake included) fails within 3 s, a dead peer is found by keepalives
            // (30 s idle, 10 s apart, 3 probes); a server that keeps TCP alive and never answers is bounded only from
            // outside (FPM's request_terminate_timeout, the queue supervisor's deadlines; docs/operations.md › Timeouts)
            'connectTimeoutSeconds' => 3,
        ],
    ],
];

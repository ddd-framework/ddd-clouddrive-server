<?php

declare(strict_types=1);

/**
 * The database of the service: PostgreSQL only, no table prefix (`Base.Database`, read per key with
 * `Config::getSetting()`). Where the server runs and its credentials are environment variables:
 * PLATFORM_DB_DEFAULT_{HOST,PORT,DATABASE,USER,PASSWORD,SERVER_VERSION,DIRECT_HOST,DIRECT_PORT} (docs/operations.md).
 */
return [
    'tablePrefix' => '',
    'scopes' => [
        'DEFAULT' => [
            'driver' => 'pdo_pgsql',
            'doctrineProxyGenerationMode' => 'AUTOGENERATE_FILE_NOT_EXISTS',
        ],
    ],
];

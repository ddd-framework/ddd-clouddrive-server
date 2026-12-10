<?php

declare(strict_types=1);

/**
 * The service's object store `clouddrive` (the drive bucket, one per environment).
 * Where the bucket is and its credentials come from the environment: PLATFORM_STORAGE_CLOUDDRIVE_{URL,REGION,BUCKET,
 * ACCESS_KEY_ID,SECRET_ACCESS_KEY} (docs/operations.md); the store's settings (driver, path style, HTTP version,
 * prefix) are here or in a deployment's file of the same path. Only this service holds the bucket's credentials.
 */
return [
    'stores' => [
        'clouddrive' => [
            'driver' => 's3',
            'pathStyle' => false,
            'httpVersion' => '1.1',
        ],
    ],
];

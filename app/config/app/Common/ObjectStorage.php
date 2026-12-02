<?php

declare(strict_types=1);

/**
 * The service's object store `clouddrive` (the drive bucket, one per environment).
 * Every value comes from the environment: OBJECT_STORAGE_CLOUDDRIVE_{DRIVER,ENDPOINT,REGION,BUCKET,ACCESS_KEY,
 * SECRET_KEY,PATH_STYLE,HTTP_VERSION} (docs/operations.md). Only this service holds the bucket's credentials.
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

<?php

declare(strict_types=1);

/**
 * The stage `test` of the reference kernel: the drive's bytes in a local directory (PLATFORM_STORAGE_CLOUDDRIVE_DIR,
 * set by the suite), below a prefix (one bucket for several workspaces: the service works below its prefix only)
 */
return [
    'stores' => [
        'clouddrive' => ['driver' => 'filesystem', 'prefix' => 'ws-a'],
    ],
];

<?php

declare(strict_types=1);

/**
 * The worker list of the service is the package's `config/system/workers.yaml`, beside `app/`, not below the kernel's
 * root dir (Core's default `config/system/workers.yaml` is relative to `app/`). An absolute path, so `app:workers:check`
 * and `app:workers:list` find it in the image (`/srv/clouddrive/config/system/workers.yaml`) and in a checkout alike;
 * a deployment's file of the same path may name another. The worker monitoring (`enabled`) stays off. Guarded by
 * tests/Kernel/WorkerDefinitionFileTest.php.
 */
return [
    'definitionFile' => dirname(__DIR__, 4) . '/config/system/workers.yaml',
];

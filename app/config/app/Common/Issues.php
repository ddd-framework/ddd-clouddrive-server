<?php

declare(strict_types=1);

/**
 * Core's issues log of the service (Monolog channel `issues`, `Common.Issues`, read per key): ECS JSON lines on stderr
 * for the log collector, under the service's own name. `PLATFORM_LOGGING_WORKSPACE` (the workspace code or `prod`) stays
 * an environment value of the deployment. A deployment's file of the same path replaces this one.
 */
return [
    'target' => 'stderr',
    'serviceName' => 'clouddrive-server',
];

<?php

declare(strict_types=1);

/**
 * The stage `test-multi-tenant` of the reference kernel: the settings of the stage `test`, the control store in the
 * schema of the multi-tenant suites (its own role, tests/Support/TenantControlStoreTestTrait.php). Never in the image.
 */
return ['controlStore' => ['schema' => 'drive_control_mt_test']] + require dirname(__DIR__, 3) . '/test/CloudDrive/Server/settings.php';

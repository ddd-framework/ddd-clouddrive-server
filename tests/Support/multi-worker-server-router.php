<?php

declare(strict_types=1);

/**
 * Router of `php -S` for {@see \DDD\Tests\CloudDriveServer\Support\MultiWorkerTestServer}: the process environment
 * copied into $_ENV and $_SERVER (the built-in server fills them only per `variables_order`), then every request to
 * the reference kernel's front controller.
 */
foreach (getenv() as $variableName => $value) {
    $_ENV[$variableName] ??= $value;
    $_SERVER[$variableName] ??= $value;
}
$frontControllerPath = dirname(__DIR__, 2) . '/app/public/index.php';
$_SERVER['SCRIPT_FILENAME'] = $frontControllerPath;
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $frontControllerPath;

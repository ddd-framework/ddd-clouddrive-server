<?php

declare(strict_types=1);

/**
 * Router of `php -S` for {@see \DDD\Tests\CloudDriveServer\Support\MultiWorkerTestServer}: the process environment
 * copied into $_ENV and $_SERVER (the built-in server fills them only per `variables_order`), then every request to
 * the reference kernel's front controller. With `DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY` every request passes the
 * gateway's admission first, as nginx routes it ({@see \DDD\Tests\CloudDriveServer\Support\GatewayEmulationTestRouter}).
 */
foreach (getenv() as $variableName => $value) {
    $_ENV[$variableName] ??= $value;
    $_SERVER[$variableName] ??= $value;
}
// with DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY: the shipped nginx gateway, emulated (GatewayEmulationTestRouter)
if (is_string(getenv('DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY')) && getenv('DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY') !== '') {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (!\DDD\Tests\CloudDriveServer\Support\GatewayEmulationTestRouter::admitOrAnswer((string)getenv('DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY'))) {
        return true;
    }
}
$frontControllerPath = dirname(__DIR__, 2) . '/app/public/index.php';
$_SERVER['SCRIPT_FILENAME'] = $frontControllerPath;
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $frontControllerPath;

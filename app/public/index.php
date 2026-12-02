<?php

declare(strict_types=1);

/**
 * The service's front controller (php-fpm behind nginx in the image): /api/drive/*, /drive-content/*, /healthz, /readyz.
 */

use DDD\Modules\CloudDriveServer\Kernel\CloudDriveServerEnvironment;
use DDD\Modules\CloudDriveServer\Kernel\CloudDriveServerKernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (!defined('APP_PREFIX')) {
    define('APP_PREFIX', 'clouddrive');
}
CloudDriveServerEnvironment::load(dirname(__DIR__));
$kernel = new CloudDriveServerKernel((string)$_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

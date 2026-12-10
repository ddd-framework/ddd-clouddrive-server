<?php

declare(strict_types=1);

/**
 * The package's test bootstrap: the reference kernel (app/) in the `test` environment with generated keys and the
 * throwaway PostgreSQL of tests/Integration/docker-compose.yml (database tests only with DDD_CLOUDDRIVE_SERVER_TEST_DB=1).
 * The compiled container goes below the system temp directory, keyed by the package source.
 */

use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Kernel\CloudDriveServerKernel;
use DDD\Tests\CloudDriveServer\Support\LimitReportingTestDriveMalwareScanner;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\TestKernelDirectories;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;

ini_set('memory_limit', '1G');
require dirname(__DIR__) . '/vendor/autoload.php';
if (!defined('APP_PREFIX')) {
    define('APP_PREFIX', 'clouddrive-test');
}
ServerTestEnvironment::apply();
ServerTestEnvironment::overrideSettings();
(new TestKernelDirectories(dirname(__DIR__)))->apply();
$kernel = new CloudDriveServerKernel('test', false);
$kernel->boot();
TestKernelRegistry::set($kernel);
// the suite's scanner (setting malwareScanner = test-clean): CLEAN with a recorded limit, beside the module's own
/** @var DriveMalwareScannersService $driveMalwareScannersService */
$driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
$driveMalwareScannersService->setDriveMalwareScanners([new LimitReportingTestDriveMalwareScanner()]);

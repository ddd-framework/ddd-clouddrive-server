<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer;

use DDD\Testing\UntrustedInput\UntrustedSinkScanTestCase;

/**
 * Every raw sink call of the server package goes through a helper of DDD\Infrastructure\Untrusted or is listed in
 * config/untrusted-sinks-allowlist.php with its reason.
 */
class UntrustedSinkScanTest extends UntrustedSinkScanTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Kernel\CloudDriveServerKernel;

/** The kernel the bootstrap booted once; every test shares it */
class TestKernelRegistry
{
    protected static ?CloudDriveServerKernel $kernel = null;

    public static function set(CloudDriveServerKernel $kernel): void
    {
        static::$kernel = $kernel;
    }

    public static function get(): CloudDriveServerKernel
    {
        return static::$kernel;
    }
}

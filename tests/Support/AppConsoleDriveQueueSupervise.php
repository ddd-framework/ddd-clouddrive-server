<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Symfony\Commands\CloudDrive\DriveQueueSupervise;

/** The supervisor run from a test: its child is `messenger:consume` of the reference kernel's console */
class AppConsoleDriveQueueSupervise extends DriveQueueSupervise
{
    protected function findConsolePath(): string
    {
        return dirname(__DIR__, 2) . '/app/bin/console';
    }
}

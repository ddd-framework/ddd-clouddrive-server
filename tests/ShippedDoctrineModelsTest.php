<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer;

use DDD\Testing\Modules\ShippedDoctrineModelsTestCase;

/** The shipped Doctrine models of the server entities are what the generator makes of them (regenerate on a change) */
class ShippedDoctrineModelsTest extends ShippedDoctrineModelsTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }
}

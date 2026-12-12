<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage;
use DDD\Testing\Isolation\ProcessStateInventoryTestCase;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;
use Symfony\Component\DependencyInjection\Container;

/**
 * Every place a drive process keeps state between jobs or requests is classified for multi-tenant processes
 * (config/process-state-classification.php): reset when the tenant changes, keyed by tenant, tenant-neutral with its
 * reason, or forbidden in multi-tenant mode. The static properties of the scan and of the loaded classes, and the
 * properties of the reference kernel's services.
 */
class ProcessStateInventoryTest extends ProcessStateInventoryTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function getContainerForInventory(): ?Container
    {
        // the client package's messages hold static state too: loaded whatever ran before (the reflection sees loaded classes)
        class_exists(RefreshDriveSpaceTitlesMessage::class);
        $container = TestKernelRegistry::get()->getContainer();
        return $container instanceof Container ? $container : null;
    }
}

<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;
use PHPUnit\Framework\TestCase;

class ReferenceKernelBootTest extends TestCase
{
    public function testTheClientEntityResolvesToTheServersDerivedClass(): void
    {
        self::assertNotNull(TestKernelRegistry::get()->getContainer());
        self::assertInstanceOf(ServerDriveNode::class, DriveNode::newInstance());
    }
}

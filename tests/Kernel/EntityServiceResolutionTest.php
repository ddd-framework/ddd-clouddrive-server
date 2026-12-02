<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every persisted server entity and set resolves its service: `Entity::insert()` returns null without a service, so
 * an entity whose `SERVICE_NAME` names a class that does not exist is never written, without an error.
 */
class EntityServiceResolutionTest extends TestCase
{
    public function testEveryPersistedServerEntityResolvesItsService(): void
    {
        TestKernelRegistry::get();
        $entitiesDirectory = dirname(__DIR__, 2) . '/src/Domain/CloudDrive/Entities/Server';
        $unresolvedClassNames = [];
        $checkedClassCount = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($entitiesDirectory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relativePath = substr($file->getPathname(), strlen($entitiesDirectory) + 1, -4);
            $className = 'DDD\\Domain\\CloudDrive\\Entities\\Server\\' . str_replace('/', '\\', $relativePath);
            if (!is_subclass_of($className, Entity::class) && !is_subclass_of($className, EntitySet::class)) {
                continue;
            }
            if ($className::getRepoClassInstance() === null) {
                continue;
            }
            $checkedClassCount++;
            if ($className::getService() === null) {
                $unresolvedClassNames[] = $className;
            }
        }
        $this->assertGreaterThan(10, $checkedClassCount);
        $this->assertSame([], $unresolvedClassNames);
    }
}

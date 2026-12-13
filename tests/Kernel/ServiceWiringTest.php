<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;
use PHPUnit\Framework\TestCase;

/** The request subscriber and the console commands are wired in the reference kernel; every route declares its attribute */
class ServiceWiringTest extends TestCase
{
    public function testSubscribersListen(): void
    {
        $eventDispatcher = TestKernelRegistry::get()->getContainer()->get('event_dispatcher');
        $listenerClasses = [];
        foreach (['kernel.controller_arguments', 'kernel.request', 'kernel.response'] as $eventName) {
            foreach ($eventDispatcher->getListeners($eventName) as $listener) {
                if (is_array($listener) && is_object($listener[0])) {
                    $listenerClasses[$eventName][] = get_class($listener[0]);
                }
            }
        }
        $this->assertContains(DriveRequestSubscriber::class, $listenerClasses['kernel.controller_arguments'] ?? []);
    }

    public function testCommandsAreRegistered(): void
    {
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application(TestKernelRegistry::get());
        foreach (['app:drive:maintain', 'app:drive:reconcile', 'app:drive:schema:apply', 'app:drive:spaces:create', 'app:drive:scan:rescan-blocked-by-scan-limit'] as $commandName) {
            $this->assertTrue($application->has($commandName), $commandName);
        }
    }

    public function testEveryApiRouteDeclaresDriveRoute(): void
    {
        $routes = TestKernelRegistry::get()->getContainer()->get('router')->getRouteCollection();
        $undeclared = [];
        $apiRouteCount = 0;
        $byteRouteCount = 0;
        foreach ($routes as $routeName => $route) {
            if (!str_starts_with($route->getPath(), '/api/drive/') && !str_starts_with($route->getPath(), '/drive-content/')) {
                continue;
            }
            [$controllerClass, $methodName] = explode('::', (string)$route->getDefault('_controller'));
            $reflectionMethod = new \ReflectionMethod($controllerClass, $methodName);
            if (str_starts_with($route->getPath(), '/drive-content/')) {
                // the byte routes: credential + token, no context (DriveByteRoute)
                $byteRouteCount++;
                if ($reflectionMethod->getAttributes(\DDD\Presentation\Api\Server\CloudDrive\Security\DriveByteRoute::class) === []) {
                    $undeclared[] = $routeName;
                }
                continue;
            }
            $apiRouteCount++;
            if ($reflectionMethod->getAttributes(\DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute::class) === []) {
                $undeclared[] = $routeName;
            }
        }
        $this->assertSame(103, $apiRouteCount + $byteRouteCount, 'docs/api.md has 103 route ids: 102 routes (HEAD on E4 rides the GET route) and L3, the probes; E4 has two paths (the preview lane\'s /deliveries/preview)');
        $this->assertSame([], $undeclared);
    }
}

<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Infrastructure\Libs\Config;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `X-App-Release` on every answer PHP gives: API, byte routes, probes, `/metrics`, refusals and errors. The value is
 * the environment's `APP_RELEASE` (the image's build argument of the same name), `dev` without one. Answers nginx gives
 * itself (502/504 while FPM is gone) and the empty 500 of a PHP fatal carry none (docs/operations.md › Monitoring).
 */
class DriveReleaseHeaderSubscriber implements EventSubscriberInterface
{
    public const string HEADER_RELEASE = 'X-App-Release';

    public const string ENV_RELEASE = 'APP_RELEASE';

    public const string DEFAULT_RELEASE = 'dev';

    public static function getSubscribedEvents(): array
    {
        // last: no other listener replaces the answer after it
        return [KernelEvents::RESPONSE => ['onResponse', -1000]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set(self::HEADER_RELEASE, static::getRelease());
    }

    public static function getRelease(): string
    {
        $release = trim((string)(Config::getEnv(self::ENV_RELEASE) ?? ''));
        return $release !== '' ? $release : self::DEFAULT_RELEASE;
    }
}

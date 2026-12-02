<?php

declare(strict_types=1);

// The drive service: the framework, the DDD bundle and the logger. No security bundle: the service authenticates its
// callers itself (service credential, call context, byte tokens; DDD\Presentation\Api\Server\CloudDrive\Security).
return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    DDD\DDDBundle::class => ['all' => true],
    Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
];

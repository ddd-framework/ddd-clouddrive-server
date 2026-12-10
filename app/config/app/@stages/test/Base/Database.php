<?php

declare(strict_types=1);

/** The stage `test` of the reference kernel: Doctrine proxies in memory (no proxy files of a test run) */
return [
    'scopes' => [
        'DEFAULT' => ['doctrineProxyGenerationMode' => 'AUTOGENERATE_EVAL'],
    ],
];

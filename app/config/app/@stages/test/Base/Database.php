<?php

declare(strict_types=1);

/**
 * The stage `test` of the reference kernel: Doctrine proxies in memory (no proxy files of a test run); the scope
 * requirement off whatever the environment says (a suite installs tenant files at runtime and sets it per test:
 * TenantFileFixture::installMultiTenantProcess())
 */
return [
    'requireActiveScope' => false,
    'scopes' => [
        'DEFAULT' => ['doctrineProxyGenerationMode' => 'AUTOGENERATE_EVAL'],
    ],
];

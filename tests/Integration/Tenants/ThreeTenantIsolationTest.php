<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

/** The isolation tests with three tenants on three databases and three buckets (one shared drive process) */
class ThreeTenantIsolationTest extends TenantIsolationTest
{
    protected function getTenantIds(): array
    {
        return ['tenant-a', 'tenant-b', 'tenant-c'];
    }
}

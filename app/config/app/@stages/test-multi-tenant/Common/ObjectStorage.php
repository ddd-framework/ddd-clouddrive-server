<?php

declare(strict_types=1);

/** The stage `test-multi-tenant` of the reference kernel: the store settings of the stage `test` (tenants use their own buckets) */
return require dirname(__DIR__, 2) . '/test/Common/ObjectStorage.php';

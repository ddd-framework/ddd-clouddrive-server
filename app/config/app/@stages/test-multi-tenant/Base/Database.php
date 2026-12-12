<?php

declare(strict_types=1);

/**
 * The stage `test-multi-tenant` of the reference kernel (the multi-tenant suites and their consumer processes): the
 * database settings of the stage `test`, every database access inside a tenant's scope
 */
return ['requireActiveScope' => true] + require dirname(__DIR__, 2) . '/test/Base/Database.php';

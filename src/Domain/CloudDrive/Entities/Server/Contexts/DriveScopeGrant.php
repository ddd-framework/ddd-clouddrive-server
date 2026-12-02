<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Contexts;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One grant of a call context (docs/api.md 1.3 `scopeGrants`): the rights the caller holds on every space carrying one of
 * the keys. A key ending in `:*` matches every key with that prefix.
 */
class DriveScopeGrant extends ValueObject
{
    /** @var string[] */
    public array $scopeKeys = [];

    /** @var string[] READ, WRITE, MANAGE */
    public array $rights = [];

    /** Whether the grant carries `$right`: MANAGE implies WRITE, WRITE implies READ */
    public function hasRight(string $right): bool
    {
        return DriveCallClaims::rightsImply($this->rights, $right);
    }
}

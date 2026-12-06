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

    /**
     * @var bool The claim's `canEmptyTrash`: with WRITE, the grant also gives {@see DriveCallClaims::RIGHT_EMPTY_TRASH}
     *     (empty the trash, purge trashed entries) without MANAGE; ignored without WRITE
     */
    public bool $canEmptyTrash = false;

    /**
     * Whether the grant carries `$right`: MANAGE implies EMPTY_TRASH and WRITE, WRITE implies READ; EMPTY_TRASH is
     * MANAGE, or WRITE with `canEmptyTrash`
     */
    public function hasRight(string $right): bool
    {
        if ($right === DriveCallClaims::RIGHT_EMPTY_TRASH && $this->canEmptyTrash && DriveCallClaims::rightsImply($this->rights, DriveCallClaims::RIGHT_WRITE)) {
            return true;
        }
        return DriveCallClaims::rightsImply($this->rights, $right);
    }
}

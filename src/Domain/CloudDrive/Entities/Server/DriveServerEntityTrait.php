<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server;

/**
 * For the derived server entities (one per persisted client entity and set): the server entity is the persisted class of its table,
 * not a single-table-inheritance child of the client class. Core's `EntityTrait::getParentEntityClassName()` treats
 * every non-abstract entity parent of the same root namespace (`DDD\`) as an STI parent, which would make the server's
 * Doctrine model a subclass of the client's (no table of its own). Reported to Core: a parent whose only repository is
 * REMOTE (or none) should not count as an STI parent; then this trait goes.
 */
trait DriveServerEntityTrait
{
    public static function getParentEntityClassName(bool $considerOnlyClassesFromSameRootNamespace = true): ?string
    {
        return null;
    }
}

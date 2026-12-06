<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Spaces;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKeyModel;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;

/**
 * The one place that knows who may do what in the drive service (docs/api.md 1.3, 1.4): read, write
 * (upload, organise, trash, restore, commit) and manage (settings, purge). Write implies read, manage implies write;
 * EMPTY_TRASH (empty the trash, purge trashed entries) is implied by manage or given beside write by a grant's flag.
 * Every drive table filters through {@see applyRightsToSpaceQuery()}.
 *
 * Rights travel as data: a space carries scope keys (DriveSpaceScopeKeys), the call's context names the keys the
 * caller holds rights on (`scopeGrants`, `:*` matches by prefix) and the rights it holds on every space
 * (`unrestrictedRights`). SYSTEM has every right and is the only mode that reaches EXTERNAL spaces. No host is ever
 * asked.
 *
 * @method DriveSpace find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistryCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method DriveSpace update(DefaultObject &$entity, int $depth = 1)
 */
class DBDriveSpace extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveSpace::class;
    public const string BASE_ORM_MODEL = DBDriveSpaceModel::class;

    public const string RIGHT_READ = 'READ';
    public const string RIGHT_WRITE = 'WRITE';
    public const string RIGHT_MANAGE = 'MANAGE';

    /** @var string Empty the trash and purge trashed entries: MANAGE, or WRITE with a grant's `canEmptyTrash` */
    public const string RIGHT_EMPTY_TRASH = DriveCallClaims::RIGHT_EMPTY_TRASH;

    /** @var string The alias of the scope key rows inside the rights subquery */
    public const string SCOPE_KEY_ALIAS = 'rightsScopeKey';

    /**
     * Adds the conditions under which the caller has `$right` on the space rows of `$spaceAlias`; true when conditions
     * were added, false when the caller has the right on every space (SYSTEM, or the right in `unrestrictedRights`).
     */
    public static function applyRightsToSpaceQuery(DoctrineQueryBuilder &$queryBuilder, string $spaceAlias, string $right): bool
    {
        $driveCallClaims = DriveCallContextService::instance()->getClaims();
        if ($driveCallClaims->hasUnrestrictedRight($right)) {
            return false;
        }
        $exactKeys = $driveCallClaims->findExactScopeKeysWithRight($right);
        $prefixes = $driveCallClaims->findScopeKeyPrefixesWithRight($right);
        $parameterPrefix = $spaceAlias . '_' . strtolower($right);
        if ($exactKeys === [] && $prefixes === []) {
            $queryBuilder->andWhere('1 = 0');
            return true;
        }
        $keyAlias = self::SCOPE_KEY_ALIAS . '_' . $parameterPrefix;
        $keyConditions = [];
        if ($exactKeys !== []) {
            $keyConditions[] = "{$keyAlias}.scopeKey IN (:{$parameterPrefix}_keys)";
            $queryBuilder->setParameter("{$parameterPrefix}_keys", $exactKeys);
        }
        foreach (array_values($prefixes) as $prefixIndex => $prefix) {
            $keyConditions[] = "{$keyAlias}.scopeKey LIKE :{$parameterPrefix}_prefix{$prefixIndex}";
            $queryBuilder->setParameter("{$parameterPrefix}_prefix{$prefixIndex}", addcslashes($prefix, '%_\\') . '%');
        }
        $queryBuilder->andWhere(
            "{$spaceAlias}.id IN (SELECT {$keyAlias}.driveSpaceId FROM " . DBDriveSpaceScopeKeyModel::class . " {$keyAlias} WHERE "
            . implode(' OR ', $keyConditions) . ')'
        );
        return true;
    }

    /**
     * Leaves out EXTERNAL spaces (roots of a drive connection) for USER calls: only SYSTEM reaches them (docs/api.md 1.4).
     */
    public static function applyExternalSpaceExclusion(DoctrineQueryBuilder &$queryBuilder, string $spaceAlias): void
    {
        if (DriveCallContextService::instance()->isSystem()) {
            return;
        }
        $queryBuilder->andWhere("{$spaceAlias}.spaceKind <> :{$spaceAlias}_externalSpaceKind")->setParameter("{$spaceAlias}_externalSpaceKind", DriveSpace::EXTERNAL_SPACE_KIND);
    }

    /** {@see applyRightsToSpaceQuery()} unless rights are switched off (a system operation inside the service) */
    public static function applyRightsToSpaceQueryWhenRestricted(DoctrineQueryBuilder &$queryBuilder, string $spaceAlias, string $right): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        return static::applyRightsToSpaceQuery($queryBuilder, $spaceAlias, $right);
    }

    public static function applyReadRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        static::applyExternalSpaceExclusion($queryBuilder, static::getBaseModelAlias());
        static::applyRightsToSpaceQuery($queryBuilder, static::getBaseModelAlias(), self::RIGHT_READ);
        return true;
    }

    public static function applyUpdateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        static::applyExternalSpaceExclusion($queryBuilder, static::getBaseModelAlias());
        static::applyRightsToSpaceQuery($queryBuilder, static::getBaseModelAlias(), self::RIGHT_MANAGE);
        return true;
    }

    public static function applyDeleteRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        return static::applyUpdateRightsQuery($queryBuilder);
    }

    /** Spaces are created by SYSTEM calls only (K1) after the service's own checks */
    public static function applyCreateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        return false;
    }
}

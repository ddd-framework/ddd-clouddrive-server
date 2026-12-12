<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Contexts;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The verified call context of one call (docs/api.md 1.3): who acts, in which mode and with which rights. Built by
 * {@see \DDD\Presentation\Api\Server\CloudDrive\Security\DriveCallContextVerifier} from the host-signed JWS, or by the
 * service itself for its own jobs and commands (SYSTEM).
 */
class DriveCallClaims extends ValueObject
{
    public const string MODE_USER = 'USER';
    public const string MODE_SYSTEM = 'SYSTEM';

    public const string AUDIENCE_INTERNAL = 'INTERNAL';
    public const string AUDIENCE_SHARED = 'SHARED';

    public const string RIGHT_READ = 'READ';
    public const string RIGHT_WRITE = 'WRITE';
    public const string RIGHT_MANAGE = 'MANAGE';

    /**
     * @var string Empty a space's trash and purge its trashed entries (G4, G5, D9): implied by MANAGE, or given beside
     *     WRITE by a scope grant's `canEmptyTrash` ({@see DriveScopeGrant::hasRight()}). No rank of its own in
     *     {@see RIGHTS_IN_ORDER}: a claim never names it in `rights`
     */
    public const string RIGHT_EMPTY_TRASH = 'EMPTY_TRASH';

    /** @var string[] Lowest first: a right implies every right before it */
    public const array RIGHTS_IN_ORDER = [self::RIGHT_READ, self::RIGHT_WRITE, self::RIGHT_MANAGE];

    /** @var string The credential kind of the call: NORMAL, READ_ONLY or TRANSFER (docs/api.md 1.2) */
    public const string CREDENTIAL_NORMAL = 'NORMAL';
    public const string CREDENTIAL_READ_ONLY = 'READ_ONLY';

    /** @var string A transfer proxy's credential: the working-copy byte routes only (`/drive-content/workingCopies/…`) */
    public const string CREDENTIAL_TRANSFER = 'TRANSFER';

    public const array CREDENTIAL_KINDS = [self::CREDENTIAL_NORMAL, self::CREDENTIAL_READ_ONLY, self::CREDENTIAL_TRANSFER];

    public string $mode = self::MODE_SYSTEM;

    /** @var string `account:<id>`; SYSTEM: `system:<job>` */
    public string $principalKey = 'system:service';

    public ?string $onBehalfOfPrincipalKey = null;

    public string $audience = self::AUDIENCE_INTERNAL;

    /** @var string[] Rights on every space (ignored in SYSTEM) */
    public array $unrestrictedRights = [];

    public DriveScopeGrants $scopeGrants;

    /** @var string|null The host deployment (`iss`); null for the service's own jobs */
    public ?string $hostId = null;

    public string $credentialKind = self::CREDENTIAL_NORMAL;

    /** @var string|null Multi-tenant mode: the tenant of the credential (the active tenant of the call); null single-tenant */
    public ?string $tenantId = null;

    public function __construct()
    {
        $this->scopeGrants = new DriveScopeGrants();
    }

    /** The service's own context: SYSTEM, for its workers, crons and commands */
    public static function forSystem(string $jobName): static
    {
        $driveCallClaims = new static();
        $driveCallClaims->mode = self::MODE_SYSTEM;
        $driveCallClaims->principalKey = 'system:' . $jobName;
        return $driveCallClaims;
    }

    public function isSystem(): bool
    {
        return $this->mode === self::MODE_SYSTEM;
    }

    public function isReadOnly(): bool
    {
        return $this->credentialKind === self::CREDENTIAL_READ_ONLY;
    }

    /** Whether the caller holds `$right` on every space (SYSTEM always) */
    public function hasUnrestrictedRight(string $right): bool
    {
        return $this->isSystem() || static::rightsImply($this->unrestrictedRights, $right);
    }

    /**
     * The exact scope keys the caller holds `$right` on (keys without the `:*` suffix)
     *
     * @return string[]
     */
    public function findExactScopeKeysWithRight(string $right): array
    {
        $exactKeys = [];
        foreach ($this->findGrantedScopeKeysWithRight($right) as $scopeKey) {
            if (!str_ends_with($scopeKey, ':*')) {
                $exactKeys[$scopeKey] = true;
            }
        }
        return array_keys($exactKeys);
    }

    /**
     * The scope key prefixes the caller holds `$right` on (a key `worldFiles:*` gives the prefix `worldFiles:`)
     *
     * @return string[]
     */
    public function findScopeKeyPrefixesWithRight(string $right): array
    {
        $prefixes = [];
        foreach ($this->findGrantedScopeKeysWithRight($right) as $scopeKey) {
            if (str_ends_with($scopeKey, ':*')) {
                $prefixes[substr($scopeKey, 0, -1)] = true;
            }
        }
        return array_keys($prefixes);
    }

    /**
     * Every non-empty scope key of the grants that carry `$right`, as granted (exact keys and `:*` patterns)
     *
     * @return string[]
     */
    protected function findGrantedScopeKeysWithRight(string $right): array
    {
        $scopeKeys = [];
        foreach ($this->scopeGrants->getElements() as $driveScopeGrant) {
            if (!$driveScopeGrant->hasRight($right)) {
                continue;
            }
            foreach ($driveScopeGrant->scopeKeys as $scopeKey) {
                $scopeKey = (string)$scopeKey;
                if ($scopeKey !== '') {
                    $scopeKeys[] = $scopeKey;
                }
            }
        }
        return $scopeKeys;
    }

    /** Whether `$scopeKeys` of a space give the caller `$right` (the same rule as the rights query) */
    public function hasRightOnScopeKeys(array $scopeKeys, string $right): bool
    {
        if ($this->hasUnrestrictedRight($right)) {
            return true;
        }
        $exactKeys = $this->findExactScopeKeysWithRight($right);
        $prefixes = $this->findScopeKeyPrefixesWithRight($right);
        foreach ($scopeKeys as $scopeKey) {
            if (in_array($scopeKey, $exactKeys, true)) {
                return true;
            }
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string)$scopeKey, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a list of rights implies `$right`: MANAGE implies EMPTY_TRASH and WRITE, WRITE implies READ.
     *
     * @param string[] $rights
     */
    public static function rightsImply(array $rights, string $right): bool
    {
        if ($right === self::RIGHT_EMPTY_TRASH) {
            // a list of rights gives EMPTY_TRASH through MANAGE only; the grant's flag adds it beside WRITE
            $right = self::RIGHT_MANAGE;
        }
        $wantedRank = array_search($right, self::RIGHTS_IN_ORDER, true);
        if ($wantedRank === false) {
            return false;
        }
        foreach ($rights as $heldRight) {
            $heldRank = array_search($heldRight, self::RIGHTS_IN_ORDER, true);
            if ($heldRank !== false && $heldRank >= $wantedRank) {
                return true;
            }
        }
        return false;
    }
}

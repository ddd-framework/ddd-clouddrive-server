<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One served entry of the tenant file (docs/operations.md › Tenants). Holds hashes, fingerprints, digests and paths,
 * never a secret value: the secrets are read from `<secretsRoot>/<id>/` when a resource of this generation is built
 * ({@see DriveTenantSecrets::readVerified()}).
 *
 * - `scope`: the Core database scope `T_<ID>` (upper case, `-` → `_`; injective because ids hold no `_`), never
 *   `DEFAULT`.
 * - `generation`: the tenant generation, a hash of the entry and of the digests of its secret files; every resource
 *   built for the tenant (connections, store, settings) is keyed by it, so a rotation is a new generation.
 * - `databaseIdentity`: 16 hex characters of the database fingerprint; part of every cache and lock key of the tenant,
 *   so a key written against an earlier database of the same tenant is never read against a new one.
 */
#[Exclude]
class DriveTenant
{
    public const string ID_PATTERN = '/^[a-z][a-z0-9-]{0,38}[a-z0-9]$/';

    public const array RESERVED_IDS = ['default', 'platform', 'all'];

    public const string SCOPE_PREFIX = 'T_';

    /**
     * @param string[] $sourceStores
     * @param array<string, string> $secretDigests sha256 per secret file name (flat strings)
     * @param array<string, mixed> $settingsOverlay the allowlisted overrides ({@see DriveTenantSettingsAllowlist})
     */
    public function __construct(
        public readonly string $id,
        public readonly string $generation,
        public readonly bool $isEnabled,
        public readonly DriveTenantHosts $hosts,
        public readonly DriveTenantShares $shares,
        public readonly DriveTenantLimits $limits,
        public readonly string $databaseFingerprint,
        public readonly string $bucketFingerprint,
        public readonly string $secretDirectory,
        protected array $secretDigests = [],
        protected array $settingsOverlay = [],
        public readonly ?int $legacyTokenKeysUntil = null,
        public readonly array $sourceStores = [],
    ) {
    }

    public static function buildScopeOfTenantId(string $tenantId): string
    {
        return self::SCOPE_PREFIX . strtoupper(str_replace('-', '_', $tenantId));
    }

    public function getScope(): string
    {
        return static::buildScopeOfTenantId($this->id);
    }

    public function getDatabaseIdentity(): string
    {
        return substr((string)preg_replace('/^hmac:/', '', $this->databaseFingerprint), 0, 16);
    }

    /** @return array<string, string> the digests the generation was built from */
    public function getSecretDigests(): array
    {
        return $this->secretDigests;
    }

    public function hasSettingOverride(string $settingPath): bool
    {
        $node = $this->settingsOverlay;
        foreach (explode('.', $settingPath) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
        }
        return true;
    }

    /** The override of a setting path; null when there is none ({@see hasSettingOverride()} tells an override of null) */
    public function getSettingOverride(string $settingPath): mixed
    {
        $node = $this->settingsOverlay;
        foreach (explode('.', $settingPath) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }
        return $node;
    }

    /** @return array<string, mixed> */
    public function getSettingsOverlay(): array
    {
        return $this->settingsOverlay;
    }

    /** A copy without the hosts named (a hostId found in two entries leaves both) or without some credential hashes */
    /** This tenant without the legacy token window ({@see DriveTenantRegistryLoader}: shared by two entries) */
    public function withoutLegacyTokenKeys(): static
    {
        return new static(
            $this->id,
            $this->generation,
            $this->isEnabled,
            $this->hosts,
            $this->shares,
            $this->limits,
            $this->databaseFingerprint,
            $this->bucketFingerprint,
            $this->secretDirectory,
            $this->secretDigests,
            $this->settingsOverlay,
            null,
            $this->sourceStores
        );
    }

    public function withHosts(DriveTenantHosts $driveTenantHosts): static
    {
        return new static(
            $this->id,
            $this->generation,
            $this->isEnabled,
            $driveTenantHosts,
            $this->shares,
            $this->limits,
            $this->databaseFingerprint,
            $this->bucketFingerprint,
            $this->secretDirectory,
            $this->secretDigests,
            $this->settingsOverlay,
            $this->legacyTokenKeysUntil,
            $this->sourceStores
        );
    }
}

<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One loaded generation of the tenant file (docs/operations.md › Tenants): the served tenants, the skipped entries
 * and the platform block. Immutable; a reload builds a new one ({@see DriveTenantRegistryLoader}). Holds hashes,
 * fingerprints, digests and paths, never a secret value.
 */
#[Exclude]
class DriveTenantRegistry
{
    public const string CREDENTIAL_KIND_NORMAL = 'NORMAL';
    public const string CREDENTIAL_KIND_READ_ONLY = 'READ_ONLY';
    public const string CREDENTIAL_KIND_TRANSFER = 'TRANSFER';
    public const string CREDENTIAL_KIND_PLATFORM = 'PLATFORM';

    public const array CREDENTIAL_KINDS = [self::CREDENTIAL_KIND_NORMAL, self::CREDENTIAL_KIND_READ_ONLY, self::CREDENTIAL_KIND_TRANSFER];

    public function __construct(
        public readonly string $generation,
        public readonly DriveTenants $tenants,
        public readonly DriveTenantSkippedEntries $skippedEntries,
        public readonly DriveTenantPlatform $platform,
        public readonly ?string $loadError = null,
        /** @var array<string, int> tenants serving their previous generation: since when their secrets do not match */
        protected array $bindingMismatchSinceByTenantId = [],
    ) {
    }

    /**
     * This registry with previous generations of tenants whose secrets do not match yet
     * ({@see DriveTenantRegistryLoader::retainPreviousGenerations()})
     *
     * @param array<string, int> $bindingMismatchSinceByTenantId
     */
    public function withRetainedTenants(DriveTenants $retainedTenants, array $bindingMismatchSinceByTenantId): static
    {
        $driveTenants = new DriveTenants();
        foreach ($this->tenants->getElements() as $driveTenant) {
            $driveTenants->add($driveTenant);
        }
        foreach ($retainedTenants->getElements() as $retainedTenant) {
            $driveTenants->add($retainedTenant);
        }
        return new static($this->generation . '+' . substr(hash('sha256', (string)json_encode($bindingMismatchSinceByTenantId) . implode(',', array_map(static fn (DriveTenant $driveTenant): string => $driveTenant->generation, $retainedTenants->getElements()))), 0, 8),
            $driveTenants, $this->skippedEntries, $this->platform, $this->loadError, $bindingMismatchSinceByTenantId);
    }

    /** Since when a tenant serves its previous generation (its secrets do not match its entry); null = it matches */
    public function findBindingMismatchSince(string $tenantId): ?int
    {
        return $this->bindingMismatchSinceByTenantId[$tenantId] ?? null;
    }

    /** @return string[] the tenants serving a previous generation for at least `$seconds` */
    public function findTenantIdsWithBindingMismatchOlderThan(int $seconds, int $now): array
    {
        return array_values(array_map('strval', array_keys(array_filter($this->bindingMismatchSinceByTenantId, static fn (int $since): bool => $now - $since >= $seconds))));
    }

    /** Whether a credential hash belongs to a served tenant or the platform */
    public function isCredentialHashTaken(string $credentialHash): bool
    {
        $isTaken = in_array($credentialHash, $this->platform->credentialHashes, true);
        foreach ($this->tenants->getElements() as $driveTenant) {
            foreach ($driveTenant->hosts->getElements() as $driveTenantHost) {
                foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                    $isTaken = $isTaken || hash_equals($driveTenantCredential->sha256, $credentialHash);
                }
            }
        }
        return $isTaken;
    }

    /**
     * The tenant id of a credential of an entry skipped with `SECRET_BINDING_MISMATCH` (its secrets and its entry do
     * not match yet): its caller gets 503 `TENANT_UNAVAILABLE`, never data. Null when none.
     */
    public function findBindingPendingTenantIdOfCredential(#[\SensitiveParameter] string $credential): ?string
    {
        $credentialHash = hash('sha256', $credential);
        $pendingTenantId = null;
        foreach ($this->skippedEntries->getElements() as $driveTenantSkippedEntry) {
            foreach ($driveTenantSkippedEntry->pendingCredentialHashes as $pendingCredentialHash) {
                if (hash_equals($pendingCredentialHash, $credentialHash)) {
                    $pendingTenantId = $driveTenantSkippedEntry->tenantIdOrIndex;
                }
            }
        }
        return $pendingTenantId;
    }

    public static function createEmpty(?string $loadError = null): static
    {
        return new static('empty', new DriveTenants(), new DriveTenantSkippedEntries(), new DriveTenantPlatform(), $loadError);
    }

    /** A served, enabled tenant; null for an unknown, skipped or disabled one */
    public function findServedTenant(string $tenantId): ?DriveTenant
    {
        $driveTenant = $this->tenants->findById($tenantId);
        return $driveTenant !== null && $driveTenant->isEnabled ? $driveTenant : null;
    }

    /**
     * A verified entry, enabled or not (an entry skipped by the loader is never one); null for an unknown or skipped
     * one. Only for the onboarding commands of a disabled entry (schema, store check): nothing else serves it.
     */
    public function findVerifiedTenant(string $tenantId): ?DriveTenant
    {
        return $this->tenants->findById($tenantId);
    }

    /**
     * The tenant, host and kind of a credential, or the platform for a platform credential; null when unknown (a
     * skipped or disabled entry's credentials are unknown). Every hash of the file is compared, without an early exit.
     */
    public function resolveCredential(#[\SensitiveParameter] string $credential): ?DriveTenantCredentialMatch
    {
        $credentialHash = hash('sha256', $credential);
        $match = null;
        foreach ($this->tenants->getElements() as $driveTenant) {
            foreach ($driveTenant->hosts->getElements() as $driveTenantHost) {
                foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                    if (hash_equals($driveTenantCredential->sha256, $credentialHash) && $driveTenant->isEnabled) {
                        $match = new DriveTenantCredentialMatch($driveTenant->id, $driveTenantHost->hostId, $driveTenantCredential->kind);
                    }
                }
            }
        }
        $tenantMatch = $match;
        foreach ($this->platform->credentialHashes as $platformCredentialHash) {
            if (hash_equals($platformCredentialHash, $credentialHash)) {
                $match = new DriveTenantCredentialMatch(null, null, self::CREDENTIAL_KIND_PLATFORM, true);
            }
        }
        // a hash that is a tenant's and the platform's authenticates nobody (the loader removes it; checked again here)
        return $tenantMatch !== null && $match?->isPlatform ? null : $match;
    }

    /** The context key of a host of a tenant (base64 of the raw Ed25519 key); null when unknown */
    public function findContextPublicKey(string $tenantId, string $hostId, string $keyId): ?string
    {
        $driveTenantHost = $this->findServedTenant($tenantId)?->hosts->findByHostId($hostId);
        if ($driveTenantHost === null) {
            return null;
        }
        $publicKey = null;
        foreach ($driveTenantHost->contextKeys->getElements() as $driveTenantContextKey) {
            if (hash_equals($driveTenantContextKey->keyId, $keyId)) {
                $publicKey = $driveTenantContextKey->publicKeyBase64;
            }
        }
        return $publicKey;
    }
}

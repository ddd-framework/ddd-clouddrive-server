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
    ) {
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

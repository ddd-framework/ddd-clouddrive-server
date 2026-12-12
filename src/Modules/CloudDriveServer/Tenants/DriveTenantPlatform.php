<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The `platform` block of the tenant file: platform-only values, never per tenant.
 *
 * - `consumers`: live consumers per queue the fairness rule plans with (Σ reserved ≤ consumers − 1, burst ≤
 *   consumers − 1 where consumers > 1);
 * - `webSlots`: admission slots of a web pod (`pm.max_children` − 2); Σ web reserved ≤ webSlots;
 * - `credentials`: SHA-256 hashes of platform credentials (monitoring: `/metrics` with every tenant's series);
 * - `retiredTenantIds`: ids never accepted again;
 * - `secretsRoot`: the directory of the tenants' secret directories (`<secretsRoot>/<id>/`);
 * - `platformSecretsDirectory`: the platform's own secret files (fingerprint key, token signing keys);
 * - `reloadIntervalSeconds`: how often a process compares the digest of the file and the secrets.
 */
#[Exclude]
class DriveTenantPlatform
{
    public const string DEFAULT_SECRETS_ROOT = '/var/run/tenant-secrets';

    public const string DEFAULT_PLATFORM_SECRETS_DIRECTORY = '/var/run/platform-secrets';

    public const int DEFAULT_RELOAD_INTERVAL_SECONDS = 5;

    public const int DEFAULT_WEB_SLOTS = 14;

    public const array FIELD_NAMES = ['consumers', 'webSlots', 'credentials', 'retiredTenantIds', 'secretsRoot', 'platformSecretsDirectory', 'reloadIntervalSeconds'];

    /**
     * @param array<string, int> $consumersByQueue live consumers per queue name (flat ints)
     * @param string[] $credentialHashes
     * @param string[] $retiredTenantIds
     */
    public function __construct(
        protected array $consumersByQueue = [],
        public readonly int $webSlots = self::DEFAULT_WEB_SLOTS,
        public readonly array $credentialHashes = [],
        public readonly array $retiredTenantIds = [],
        public readonly string $secretsRoot = self::DEFAULT_SECRETS_ROOT,
        public readonly string $platformSecretsDirectory = self::DEFAULT_PLATFORM_SECRETS_DIRECTORY,
        public readonly int $reloadIntervalSeconds = self::DEFAULT_RELOAD_INTERVAL_SECONDS,
    ) {
    }

    public function getConsumersOfQueue(string $queueName): int
    {
        return $this->consumersByQueue[$queueName] ?? 1;
    }

    /** @return string[] */
    public function getQueueNames(): array
    {
        return array_keys($this->consumersByQueue);
    }

    /**
     * The platform without the given credential hashes (conflicting ones)
     *
     * @param string[] $credentialHashes
     */
    public function withoutCredentialHashes(array $credentialHashes): static
    {
        return new static(
            $this->consumersByQueue,
            $this->webSlots,
            array_values(array_diff($this->credentialHashes, $credentialHashes)),
            $this->retiredTenantIds,
            $this->secretsRoot,
            $this->platformSecretsDirectory,
            $this->reloadIntervalSeconds,
        );
    }
}

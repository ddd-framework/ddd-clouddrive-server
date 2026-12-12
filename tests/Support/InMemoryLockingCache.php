<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Infrastructure\Cache\Cache;
use LogicException;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use DDD\Infrastructure\Cache\Predis\Client;

/**
 * A cache shared by the objects of one test that holds values and locks in memory (as Redis or APCu would for the
 * workers of a pool), so a test of pool coordination depends on no cache backend of the machine
 */
class InMemoryLockingCache extends Cache
{
    /** @var array<string, mixed> values by key (method-local test state) */
    protected array $valuesByKey = [];

    /** @var array<string, string> lock tokens by key */
    protected array $lockTokensByKey = [];

    public function __construct()
    {
        parent::__construct([]);
    }

    public function getCacheAdapter(): Client|ApcuAdapter|RedisAdapter|PhpFilesAdapter|ChainAdapter
    {
        throw new LogicException('The in-memory test cache has no adapter.');
    }

    public function get(string ...$keys): mixed
    {
        return $this->valuesByKey[$keys[0]] ?? false;
    }

    public function set(string $key, mixed $value, ?int $ttl = null, bool $deferred = false): void
    {
        $this->valuesByKey[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->valuesByKey[$key]);
    }

    public function canHoldLocks(): bool
    {
        return true;
    }

    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        if (isset($this->lockTokensByKey[$key])) {
            return null;
        }
        return $this->lockTokensByKey[$key] = bin2hex(random_bytes(8));
    }

    public function releaseLock(string $key, string $token): bool
    {
        if (($this->lockTokensByKey[$key] ?? null) !== $token) {
            return false;
        }
        unset($this->lockTokensByKey[$key]);
        return true;
    }
}

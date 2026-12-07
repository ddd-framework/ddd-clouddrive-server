<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Predis\Client;
use LogicException;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * A cache with locks only, in this process: holds locks like APCu, or refuses every lock like APCu switched off for
 * the CLI (`apc.enable_cli=0`) or full ($isRefusingEveryLock)
 */
class ScriptedLockTestCache extends Cache
{
    /** @var string[] token by lock key */
    public array $heldLockTokens = [];

    public function __construct(public bool $isRefusingEveryLock = false)
    {
        parent::__construct([]);
    }

    public function getCacheAdapter(): Client|ApcuAdapter|RedisAdapter|PhpFilesAdapter|ChainAdapter
    {
        throw new LogicException('The scripted test cache has no adapter.');
    }

    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        $this->assertLockTtl($ttlSeconds);
        if ($this->isRefusingEveryLock || isset($this->heldLockTokens[$key])) {
            return null;
        }
        return $this->heldLockTokens[$key] = bin2hex(random_bytes(8));
    }

    public function releaseLock(string $key, string $token): bool
    {
        if (($this->heldLockTokens[$key] ?? null) !== $token) {
            return false;
        }
        unset($this->heldLockTokens[$key]);
        return true;
    }
}

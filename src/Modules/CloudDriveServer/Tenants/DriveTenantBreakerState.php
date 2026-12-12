<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The breaker of one tenant as the control store holds it (`<schema>.tenant_breakers`): failures in the current
 * window, whether it is open, when the next half-open probe is due and how often it opened in a row (the backoff).
 */
#[Exclude]
class DriveTenantBreakerState
{
    public function __construct(
        public readonly string $tenantId,
        public readonly bool $isOpen = false,
        public readonly int $failureCount = 0,
        public readonly ?int $probeDueAt = null,
        public readonly int $openCount = 0,
        public readonly int $readAt = 0,
    ) {
    }

    public static function createClosed(string $tenantId, int $readAt): static
    {
        return new static($tenantId, false, 0, null, 0, $readAt);
    }

    /** Whether the prober's half-open probe is due (open, its backoff over) */
    public function isProbeDue(int $now): bool
    {
        return $this->isOpen && ($this->probeDueAt === null || $this->probeDueAt <= $now);
    }
}

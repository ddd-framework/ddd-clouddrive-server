<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the control store knows of one tenant's queue (`<schema>.tenant_queues`, live leases): the hint (a send since
 * the last empty fetch raises `hintSequence`; `notBefore` = the earliest row that may be due, null = unknown), when it
 * was last served and how many of its jobs run now.
 */
#[Exclude]
class DriveTenantQueueState
{
    public function __construct(
        public readonly string $tenantId,
        public readonly int $hintSequence = 0,
        public readonly ?int $notBefore = null,
        public readonly int $lastServedAt = 0,
        public readonly int $runningCount = 0,
        public readonly bool $hasHint = false,
    ) {
    }

    /** Whether a fetch may find a due row: no hint yet (unknown), or one that is due */
    public function mayHaveDueWork(int $now): bool
    {
        return !$this->hasHint || $this->notBefore === null || $this->notBefore <= $now;
    }
}
